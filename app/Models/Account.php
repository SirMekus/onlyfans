<?php

namespace App\Models;

use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An OnlyFansAPI key that profile requests are made through. Rate-limit isolation
 * happens per account.
 *
 * @property-read string|null $api_key
 */
#[Fillable(['name', 'credentials', 'max_concurrency', 'requests_per_second'])]
#[Hidden(['credentials'])]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'max_concurrency' => 'integer',
            'requests_per_second' => 'integer',
        ];
    }

    /**
     * The decrypted key. The "credentials" cast encrypts on write and decrypts on read.
     *
     * @return Attribute<string|null, never>
     */
    protected function apiKey(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->credentials['api_key'] ?? null);
    }

    /**
     * @return HasMany<Profile, $this>
     */
    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class);
    }
}
