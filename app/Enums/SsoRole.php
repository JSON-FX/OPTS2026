<?php

namespace App\Enums;

enum SsoRole: string
{
    case Guest = 'guest';
    case Standard = 'standard';
    case Administrator = 'administrator';
    case SuperAdministrator = 'super_administrator';

    public function canAdminister(): bool
    {
        return in_array($this, [self::Administrator, self::SuperAdministrator], true);
    }

    public function canProcess(): bool
    {
        return $this !== self::Guest;
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    public function accessLabel(): string
    {
        return $this->canAdminister() ? 'Administer OPTS' : ($this->canProcess() ? 'Process records' : 'View records');
    }
}
