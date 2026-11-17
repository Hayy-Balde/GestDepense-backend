<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DebtPayment extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'debtpayments';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'float',
        'date' => 'date',
    ];

    /** @return BelongsTo<Debt, $this> */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Caisse, $this> */
    public function caisse(): BelongsTo
    {
        return $this->belongsTo(Caisse::class);
    }
}
