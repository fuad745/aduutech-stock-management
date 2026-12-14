<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Storekeeper = 'storekeeper';
    case Viewer = 'viewer';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Storekeeper => 'Storekeeper',
            self::Viewer => 'Viewer (read-only)',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Admin => 'danger',
            self::Storekeeper => 'primary',
            self::Viewer => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $role) {
            $options[$role->value] = $role->label();
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
