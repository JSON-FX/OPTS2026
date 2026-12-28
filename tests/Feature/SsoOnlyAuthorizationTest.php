<?php

namespace Tests\Feature;

use App\Enums\SsoRole;
use App\Http\Middleware\EnsureSsoEligibility;
use App\Models\FundType;
use App\Models\Office;
use App\Models\Particular;
use App\Models\Procurement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\SSOOfficeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SsoOnlyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    private Office $office;

    private string $role = 'standard';

    private int $authorizationStatus = 200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withMiddleware(EnsureSsoEligibility::class);
        $this->withoutVite();
        config(['services.lgu_sso.api_url' => 'https://sso.example.test']);
        Http::preventStrayRequests();
        $this->office = Office::factory()->create();
        $this->employee = User::factory()->create([
            'sso_uuid' => (string) Str::uuid(),
            'office_id' => $this->office->id,
            'sso_role' => 'super_administrator',
        ]);
        $this->mock(SSOOfficeService::class, function ($mock) {
            $mock->shouldReceive('refreshIfStale')->andReturnNull();
            $mock->shouldReceive('sync')->andReturn([]);
            $mock->shouldReceive('resolve')->andReturnUsing(fn (?int $id) => Office::where('sso_id', $id)->first());
        });
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/sso/authorize')) {
                if ($this->authorizationStatus !== 200) {
                    return Http::response(['authorized' => false], $this->authorizationStatus, ['Retry-After' => '17']);
                }

                return Http::response([
                    'authorized' => true, 'role' => $this->role,
                    'employee' => ['uuid' => $this->employee->sso_uuid, 'full_name' => 'SSO Employee', 'email' => null],
                ]);
            }

            return Http::response(['data' => [
                'uuid' => $this->employee->sso_uuid, 'full_name' => 'SSO Employee', 'initials' => 'SE',
                'role' => $this->role, 'office_id' => $this->office->sso_id,
                'office_name' => $this->office->name, 'office_abbreviation' => $this->office->abbreviation,
                'position_id' => null, 'position_title' => null,
            ]]);
        });
        $this->actingAs($this->employee)->withSession([
            'sso_token' => 'opts-test-bearer', 'sso_expires_at' => now()->addHour()->timestamp,
        ]);
    }

    public static function sharedRoles(): array
    {
        return [
            'guest' => ['guest', false, false],
            'standard' => ['standard', true, false],
            'administrator' => ['administrator', true, true],
            'super administrator' => ['super_administrator', true, true],
        ];
    }

    #[DataProvider('sharedRoles')]
    public function test_current_shared_role_controls_ui_and_direct_routes(string $role, bool $process, bool $admin): void
    {
        $this->role = $role;
        $this->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('auth.user.sso_role', $role)->where('auth.user.can_process_transactions', $process)
            ->where('auth.user.can_administer', $admin)->missing('auth.user.roles'));
        $this->get('/procurements/create')->assertStatus($process ? 200 : 403);
        $this->get('/admin/workflows')->assertStatus($admin ? 200 : 403);
        $this->assertNull($this->employee->currentSsoRole());
        $this->assertFalse($this->employee->canAdminister());
        $this->assertSame(0, DB::table('model_has_roles')->count());
    }

    public function test_historical_local_assignments_and_saved_role_cannot_elevate_a_guest(): void
    {
        $id = DB::table('roles')->insertGetId(['name' => 'Administrator', 'guard_name' => 'web']);
        DB::table('model_has_roles')->insert(['role_id' => $id, 'model_type' => User::class, 'model_id' => $this->employee->id]);
        $this->employee->setCurrentSsoRole(SsoRole::SuperAdministrator);
        $this->role = 'guest';
        $this->get('/admin/workflows')->assertForbidden();
        $this->post('/procurements', [])->assertForbidden();
        $this->assertDatabaseHas('model_has_roles', ['role_id' => $id, 'model_id' => $this->employee->id]);
        $this->assertDatabaseHas('users', ['id' => $this->employee->id, 'sso_role' => 'guest']);
        $this->assertFalse($this->employee->fresh()->canAdminister());
    }

    public function test_serialized_user_never_carries_request_authority_to_background_work(): void
    {
        $this->employee->setCurrentSsoRole(SsoRole::SuperAdministrator);
        $restored = unserialize(serialize($this->employee));
        $this->assertNull($restored->currentSsoRole());
        $this->assertFalse($restored->canAdminister());
        $this->assertFalse($restored->canProcessTransactions());
    }

    public function test_role_changes_apply_on_the_next_request_without_positive_cache(): void
    {
        $this->role = 'super_administrator';
        $this->get('/admin/workflows')->assertOk();
        $this->role = 'guest';
        $this->get('/admin/workflows')->assertForbidden();
        Http::assertSentCount(4);
        $this->assertSame(2, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sso/authorize'))->count());
    }

    #[DataProvider('sharedRoles')]
    public function test_active_office_is_required_for_processing_even_for_administrators(string $role, bool $process, bool $admin): void
    {
        $this->role = $role;
        $this->office->update(['is_active' => false]);
        $this->get('/procurements/create')->assertForbidden();
        $this->post('/procurements', [])->assertForbidden();
        $this->get('/admin/workflows')->assertStatus($admin ? 200 : 403);
        $this->assertDatabaseCount('procurements', 0);
    }

    #[DataProvider('denials')]
    public function test_revoked_grant_or_token_ends_access_without_local_fallback(int $status): void
    {
        $this->authorizationStatus = $status;
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertFalse(session()->has('sso_token'));
    }

    public static function denials(): array
    {
        return [[401], [403]];
    }

    #[DataProvider('invalidLocalExpiries')]
    public function test_missing_or_elapsed_absolute_expiry_cannot_reuse_saved_role(mixed $expiresAt): void
    {
        $this->withSession(['sso_expires_at' => $expiresAt])->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        Http::assertNothingSent();
    }

    public static function invalidLocalExpiries(): array
    {
        return [[null], [0], ['9999999999']];
    }

    public function test_cookie_authenticated_mutations_still_require_csrf(): void
    {
        $this->app['env'] = 'local';
        $this->withMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->post('/procurements', [])->assertStatus(419);
        $this->assertDatabaseCount('procurements', 0);
        Http::assertSentCount(2);
    }

    public function test_rate_limit_withholds_protected_ui_and_offers_bounded_deliberate_retry(): void
    {
        $this->authorizationStatus = 429;
        $this->post('/procurements', [])->assertStatus(503)->assertHeader('Retry-After', '17')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('Errors/SsoUnavailable')
                ->where('retryAfter', 17)->where('retryUrl', '/dashboard'));
        $this->get('/dashboard')->assertStatus(503);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('procurements', 0);
        $this->assertAuthenticated();
        $this->assertNull($this->employee->currentSsoRole());
    }

    public function test_current_sso_employee_can_create_procurement_and_all_three_documents(): void
    {
        $particular = Particular::factory()->create();
        $fund = FundType::factory()->create();
        $supplier = Supplier::factory()->create();
        $this->post('/procurements', [
            'end_user_id' => $this->office->id, 'particular_id' => $particular->id,
            'purpose' => 'Isolated SSO-only workflow test', 'abc_amount' => '1000.00',
            'date_of_entry' => now()->toDateString(),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $procurement = Procurement::sole();
        $defaults = ['ref_year' => now()->format('Y'), 'ref_month' => now()->format('m')];
        foreach ([
            ['purchase-requests', 'PR', ['fund_type_id' => $fund->id], 'purchase_requests'],
            ['purchase-orders', 'PO', ['supplier_id' => $supplier->id, 'contract_price' => '1000.00'], 'purchase_orders'],
            ['vouchers', 'VCH', ['payee' => 'Isolated test only'], 'vouchers'],
        ] as [$resource, $category, $input, $table]) {
            $this->get(route('procurements.'.$resource.'.create', $procurement))->assertOk();
            $this->post(route('procurements.'.$resource.'.store', $procurement), $input + $defaults)
                ->assertSessionHasNoErrors()->assertSessionHas('success')->assertRedirect(route('procurements.show', $procurement));
            $transaction = $procurement->transactions()->where('category', $category)->sole();
            $this->assertDatabaseHas($table, ['transaction_id' => $transaction->id]);
            $this->assertStringStartsWith($category.'-', $transaction->reference_number);
            if ($category !== 'VCH') {
                $transaction->update(['status' => 'Completed']);
            }
        }
        $this->assertSame(3, $procurement->transactions()->count());
        $this->assertSame('In Progress', $procurement->fresh()->status);
        $this->assertDatabaseCount('model_has_roles', 0);
        $this->assertSame(7, Http::recorded(fn ($request) => str_ends_with($request->url(), '/sso/authorize'))->count());
    }
}
