<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ProvisionPlanningLocalActor extends Command
{
    protected $signature = 'opts:provision-planning-local-actor';

    protected $description = 'Create the disabled, non-login actor for local Procurement Planning imports';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('This command is available only in local/testing.');

            return self::FAILURE;
        }

        $actor = User::firstOrCreate(
            ['email' => 'procurement-planning-local@integration.invalid'],
            [
                'name' => 'Procurement Planning local integration',
                'is_active' => false,
                'office_id' => null,
                'password' => null,
            ]
        );

        if ($actor->is_active || $actor->office_id !== null || $actor->sso_uuid !== null || $actor->password !== null
            || $actor->name !== 'Procurement Planning local integration') {
            $this->error('The reserved integration identity conflicts with an existing user. No user was changed.');

            return self::FAILURE;
        }

        $this->info('PLANNING_LOCAL_ACTOR_ID='.$actor->id);

        return self::SUCCESS;
    }
}
