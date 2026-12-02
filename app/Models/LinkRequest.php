<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class LinkRequest extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const TO_OWNER = 'owner';

    public const TO_OPERATOR = 'operator';

    protected $fillable = [
        'organization_id', 'product_id', 'external_ref',
        'requester_name', 'requester_email', 'delivery',
    ];

    /** @var array<string, string> */
    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $request) {
            $request->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** Firma sa medzitým mohla dostať do koša – žiadosť o nej musí vedieť aj tak. */
    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class)->withTrashed();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
