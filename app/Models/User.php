<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements FilamentUser, HasAvatar
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * `role` and `is_active` are deliberately NOT listed: they may only be
     * changed explicitly (forceFill) by code that has already verified the
     * acting user is an admin — see the Employee resource pages.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'avatar',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class)->latest();
    }

    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar ? asset('storage/' . $this->avatar) : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Authorization
    |--------------------------------------------------------------------------
    */

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->isActive();
    }

    public function isActive(): bool
    {
        return (bool) $this->is_active;
    }

    public function roleEnum(): ?UserRole
    {
        return UserRole::tryFrom(strtolower(trim((string) $this->role)));
    }

    /**
     * Case-insensitive role check. Fails closed: deactivated users and users
     * with an unknown role hold no role at all.
     *
     * @param  string|UserRole|array<int, string|UserRole>  $roles
     */
    public function hasRole(string|UserRole|array $roles): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        $current = $this->roleEnum();

        if ($current === null) {
            return false;
        }

        foreach (is_array($roles) ? $roles : [$roles] as $role) {
            $role = $role instanceof UserRole ? $role->value : strtolower(trim((string) $role));

            if ($role === $current->value) {
                return true;
            }
        }

        return false;
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::Admin);
    }

    /**
     * Admins and storekeepers may create/alter stock; viewers may not.
     */
    public function canManageStock(): bool
    {
        return $this->hasRole([UserRole::Admin, UserRole::Storekeeper]);
    }

    /*
    |--------------------------------------------------------------------------
    | Avatar
    |--------------------------------------------------------------------------
    */

    /**
     * Always returns a URL so Filament never falls back to its default
     * avatar provider (ui-avatars.com), which would send employee names to a
     * third party. Without an uploaded avatar a local SVG with the user's
     * initials is generated as a data URI.
     */
    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatar_url ?? $this->initialsAvatarDataUri();
    }

    public function initialsAvatarDataUri(): string
    {
        $words = preg_split('/\s+/u', trim((string) $this->name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $initials = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $initials .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        if ($initials === '') {
            $initials = '?';
        }

        $initials = htmlspecialchars($initials, ENT_QUOTES | ENT_XML1, 'UTF-8');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            . '<rect width="64" height="64" fill="#fef3c7"/>'
            . '<text x="32" y="33" font-family="ui-sans-serif,system-ui,sans-serif" font-size="26" font-weight="600" fill="#92400e" text-anchor="middle" dominant-baseline="central">'
            . $initials
            . '</text></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
