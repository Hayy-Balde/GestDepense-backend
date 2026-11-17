<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\InvoiceController;
use App\Http\Controllers\Api\V1\SavingController;
use App\Models\Account;
use App\Models\Caisse;
use App\Models\Category;
use App\Models\Invoice;
use App\Models\Saving;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Tests de concurrence réels : deux processus PHP écrivent en même temps sur
 * PostgreSQL. SQLite ne sait pas verrouiller une ligne (`FOR UPDATE` est
 * ignoré), ces tests sont donc réservés à PostgreSQL.
 *
 * Lancer avec : `vendor/bin/phpunit -c phpunit.pgsql.xml` (base `gestdepense_test`).
 */
class FinancialConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * Remplace `migrate:fresh`, qui échoue sur PostgreSQL quand des clés
     * étrangères empêchent de supprimer les tables dans l'ordre alphabétique.
     */
    public function runDatabaseMigrations(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP SCHEMA IF EXISTS public CASCADE');
        DB::statement('CREATE SCHEMA public');

        $this->artisan('migrate', ['--force' => true]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Les tests de concurrence nécessitent PostgreSQL (FOR UPDATE).');
        }
    }

    public function test_two_concurrent_invoice_payments_cannot_overpay(): void
    {
        $user = User::factory()->create();
        $account = $this->accountFor($user, 0);
        $invoice = Invoice::create([
            'user_id' => $user->id,
            'direction' => 'issued',
            'counterparty' => 'Client',
            'amount' => 100,
            'remaining_amount' => 100,
            'currency_code' => 'EUR',
            'issue_date' => '2026-03-01',
            'status' => 'pending',
            'account_id' => $account->id,
        ]);

        $payload = [
            'amount' => 100,
            'date' => '2026-03-02',
            'account_id' => $account->id,
        ];

        $results = $this->runConcurrently([
            fn () => $this->invoicePayment($user, $invoice->id, $payload),
            fn () => $this->invoicePayment($user, $invoice->id, $payload),
        ]);

        sort($results);
        $this->assertSame([200, 422], $results);

        $invoice->refresh();
        $this->assertEqualsWithDelta(0.0, (float) $invoice->remaining_amount, 0.001);
        $this->assertSame('paid', $invoice->status);
        $this->assertSame(1, $invoice->payments()->count());
        $this->assertEqualsWithDelta(100.0, (float) $account->fresh()->balance, 0.001);
    }

    public function test_two_concurrent_saving_deposits_cannot_overdraw_the_account(): void
    {
        $user = User::factory()->create();
        $account = $this->accountFor($user, 100);

        $savingA = $this->savingFor($user, $account);
        $savingB = $this->savingFor($user, $account);

        $payload = ['amount' => 80];

        $results = $this->runConcurrently([
            fn () => $this->savingDeposit($user, $savingA->id, $payload),
            fn () => $this->savingDeposit($user, $savingB->id, $payload),
        ]);

        sort($results);
        $this->assertSame([200, 422], $results);

        $this->assertEqualsWithDelta(20.0, (float) $account->fresh()->balance, 0.001);
        $this->assertEqualsWithDelta(
            80.0,
            (float) $savingA->fresh()->current_amount + (float) $savingB->fresh()->current_amount,
            0.001
        );
    }

    public function test_two_concurrent_caisse_expenses_cannot_exceed_the_budget(): void
    {
        $user = User::factory()->create();
        $account = $this->accountFor($user, 1000);
        $category = Category::create([
            'user_id' => $user->id,
            'name' => 'Concurrence',
            'type' => 'expense',
        ]);
        $caisse = Caisse::create([
            'user_id' => $user->id,
            'name' => 'Caisse concurrence',
            'budget_amount' => 100,
            'spent_amount' => 0,
            'currency_code' => 'EUR',
            'source_account_id' => $account->id,
        ]);

        $payload = [
            'title' => 'Dépense concurrente',
            'amount' => 80,
            'date' => '2026-03-01',
            'account_id' => null,
            'caisse_id' => $caisse->id,
            'category_id' => $category->id,
            'currency_code' => 'EUR',
        ];

        $results = $this->runConcurrently([
            fn () => $this->createExpense($user, $payload),
            fn () => $this->createExpense($user, $payload),
        ]);

        sort($results);
        $this->assertSame([201, 422], $results);

        $this->assertEqualsWithDelta(80.0, (float) $caisse->fresh()->spent_amount, 0.001);
        $this->assertEqualsWithDelta(1000.0, (float) $account->fresh()->balance, 0.001);
    }

    private function accountFor(User $user, float $balance): Account
    {
        return Account::create([
            'user_id' => $user->id,
            'name' => 'Compte concurrence',
            'type' => 'bank',
            'balance' => $balance,
            'currency_code' => 'EUR',
        ]);
    }

    private function savingFor(User $user, Account $account): Saving
    {
        return Saving::create([
            'user_id' => $user->id,
            'name' => 'Épargne concurrence',
            'target_amount' => 1000,
            'current_amount' => 0,
            'account_id' => $account->id,
            'status' => 'active',
        ]);
    }

    private function invoicePayment(User $user, string $invoiceId, array $payload): int
    {
        try {
            $request = $this->authenticatedRequest($user, '/api/v1/invoices/'.$invoiceId.'/payments', $payload);

            return app(InvoiceController::class)->payment($request, $invoiceId)->getStatusCode();
        } catch (ValidationException|BusinessException) {
            return 422;
        }
    }

    private function savingDeposit(User $user, string $savingId, array $payload): int
    {
        try {
            $request = $this->authenticatedRequest($user, '/api/v1/savings/'.$savingId.'/deposit', $payload);

            return app(SavingController::class)->deposit($request, $savingId)->getStatusCode();
        } catch (ValidationException|BusinessException) {
            return 422;
        }
    }

    private function createExpense(User $user, array $payload): int
    {
        try {
            $request = $this->authenticatedRequest($user, '/api/v1/expenses', $payload);

            return app(ExpenseController::class)->store($request)->getStatusCode();
        } catch (ValidationException|BusinessException) {
            return 422;
        }
    }

    /**
     * Construit une requête POST authentifiée et l'enregistre comme requête
     * courante.
     *
     * L'ordre compte : `app()->instance('request', …)` déclenche le
     * `rebinding` de l'AuthServiceProvider, qui remplace le résolveur
     * d'utilisateur par celui du guard. Le résolveur doit donc être posé
     * après l'enregistrement, sinon `request()->user()` renvoie null.
     */
    private function authenticatedRequest(User $user, string $uri, array $payload): Request
    {
        $request = Request::create($uri, 'POST', $payload);
        app()->instance('request', $request);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    /**
     * Lance deux closures dans deux processus simultanément.
     *
     * Les enfants sont stoppés juste avant l'action, puis repris ensemble :
     * sans cette barrière, le premier pourrait terminer avant que le second
     * n'ait lu la ligne, et le test ne prouverait rien.
     *
     * @param  array<int, callable(): int>  $callbacks
     * @return array<int, int>
     */
    private function runConcurrently(array $callbacks): array
    {
        $files = [];
        $pids = [];

        foreach ($callbacks as $index => $callback) {
            $file = tempnam(sys_get_temp_dir(), 'fintrack-concurrency-');
            $files[$index] = $file;

            $pid = pcntl_fork();

            if ($pid === -1) {
                $this->fail('Impossible de créer un processus de test.');
            }

            if ($pid === 0) {
                // L'enfant hérite du socket PostgreSQL du parent : on force une
                // nouvelle connexion avant de toucher à la base.
                DB::purge();
                DB::reconnect();

                posix_kill(posix_getpid(), SIGSTOP);

                try {
                    $status = $callback();
                    file_put_contents($file, json_encode(['status' => $status], JSON_THROW_ON_ERROR));
                    exit(0);
                } catch (\Throwable $exception) {
                    file_put_contents($file, json_encode([
                        'error' => $exception::class,
                        'message' => $exception->getMessage(),
                        'trace' => $exception->getTraceAsString(),
                    ], JSON_THROW_ON_ERROR));
                    exit(1);
                }
            }

            $pids[$index] = $pid;
        }

        // Attendre que les deux enfants soient réellement arrêtés.
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status, WUNTRACED);

            if (! pcntl_wifstopped($status)) {
                $this->fail('Un processus de test s’est arrêté avant la barrière.');
            }
        }

        // Les relâcher au même instant.
        foreach ($pids as $pid) {
            posix_kill($pid, SIGCONT);
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = [];

        foreach ($files as $index => $file) {
            $payload = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            @unlink($file);

            if (isset($payload['error'])) {
                $this->fail("Processus {$index} : {$payload['error']} — {$payload['message']}\n{$payload['trace']}");
            }

            $results[$index] = (int) $payload['status'];
        }

        return $results;
    }
}
