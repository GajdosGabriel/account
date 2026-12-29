<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * Operátor back-office aplikácie – ty a tvoj tím.
 * Zákazníci sa sem neprihlasujú, tí majú účty vo svojich projektoch.
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = ['name', 'email', 'password', 'inbox_notifications'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'inbox_notifications' => 'array',
        ];
    }

    /**
     * Či operátor chce dostať e-mailové upozornenie na novú správu v konverzácii.
     * Bez nastavenia platí spätne kompatibilné pravidlo pre prvého správcu.
     */
    public function wantsInboxNotification(Conversation $conversation, bool $isFallbackAdmin = false): bool
    {
        if ($this->inbox_notifications === null) {
            return $isFallbackAdmin;
        }

        $mode = $this->inbox_notifications['mode'] ?? 'none';

        if ($mode === 'none') {
            return false;
        }

        $products = $this->inbox_notifications['products'] ?? null;

        if (is_array($products) && $products !== [] && ! in_array($conversation->product?->key, $products, true)) {
            return false;
        }

        if ($mode === 'assigned') {
            return $conversation->assigned_user_id === $this->id;
        }

        return $mode === 'all';
    }
}
