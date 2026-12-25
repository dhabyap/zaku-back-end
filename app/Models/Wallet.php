<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

class Wallet extends Model
{
    use HasFactory;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    protected $fillable = [
        'user_id',
        'balance_cents',
        'status',
    ];

    protected $casts = [
        'balance_cents' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function addBalance(int $amountCents): bool
    {
        $this->assertPositiveAmount($amountCents);
        $this->balance_cents += $amountCents;

        return $this->save();
    }

    /** The balance may go negative: Zaku records spending, it does not hold money. */
    public function deductBalance(int $amountCents): bool
    {
        $this->assertPositiveAmount($amountCents);

        $this->balance_cents -= $amountCents;

        return $this->save();
    }

    /**
     * Apply a net change under a row lock, so simultaneous requests cannot
     * overwrite each other's balance. Must run inside a DB transaction.
     */
    public function applyDelta(int $delta): void
    {
        $this->balance_cents = (int) static::query()->whereKey($this->getKey())->lockForUpdate()->value('balance_cents');
        $this->syncOriginalAttribute('balance_cents');

        if ($delta > 0) {
            $this->addBalance($delta);
        } elseif ($delta < 0) {
            $this->deductBalance(-$delta);
        }
    }

    public function getAvailableBalance(): string
    {
        return (string) $this->balance_cents;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    private function assertPositiveAmount(int $amount): void
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Amount must be greater than zero.');
        }
    }
}
