<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToUser;
use App\Traits\DefaultsCurrency;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Caisse extends Model
{
    use BelongsToUser, HasFactory, HasUuid;
    use DefaultsCurrency;

    protected string $currencyAccountColumn = 'source_account_id';

    protected $guarded = ['id'];

    protected $casts = [
        'currency_code' => 'string',
        'budget_amount' => 'decimal:2',
        'spent_amount' => 'decimal:2',
        'status' => 'string',
    ];

    protected $attributes = [
        'spent_amount' => 0,
    ];

    protected $appends = ['remaining', 'percentage_used'];

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function sourceAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_account_id');
    }

    /**
     * Abonnements adossés à cette caisse. Dettes et factures sont liées par
     * `caisse_id` sur leurs lignes de règlement, pas par une relation ici.
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function getRemainingAttribute(): float
    {
        return (float) $this->budget_amount - (float) $this->spent_amount;
    }

    public function getPercentageUsedAttribute(): float
    {
        if ((float) $this->budget_amount <= 0) {
            return 0;
        }

        return round(((float) $this->spent_amount / (float) $this->budget_amount) * 100, 1);
    }

    public function isOverBudget(): bool
    {
        return (float) $this->spent_amount > (float) $this->budget_amount;
    }
}
