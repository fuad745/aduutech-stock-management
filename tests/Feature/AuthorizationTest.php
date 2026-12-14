<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const ABILITIES = [
        'viewAny', 'view', 'create', 'update', 'delete', 'deleteAny',
        'restore', 'restoreAny', 'forceDelete', 'forceDeleteAny', 'replicate', 'reorder',
    ];

    private const READ = ['viewAny', 'view'];
    private const WRITE = ['viewAny', 'view', 'create', 'update', 'replicate'];
    private const ALL = self::ABILITIES;

    /** model => role => abilities allowed. Anything not listed must be denied. */
    public static function matrix(): array
    {
        $inventory = ['admin' => self::ALL, 'storekeeper' => self::WRITE, 'viewer' => self::READ];
        $cases = [];

        foreach ([Product::class, Batch::class, Customer::class] as $model) {
            foreach ($inventory as $role => $allowed) {
                $cases[class_basename($model) . " / {$role}"] = [$model, $role, $allowed];
            }
        }

        // Movements: recorded by admin + storekeeper, edited by nobody, removed only by admin.
        $cases['StockMovement / admin'] = [StockMovement::class, 'admin', ['viewAny', 'view', 'create', 'delete', 'deleteAny']];
        $cases['StockMovement / storekeeper'] = [StockMovement::class, 'storekeeper', ['viewAny', 'view', 'create']];
        $cases['StockMovement / viewer'] = [StockMovement::class, 'viewer', self::READ];

        // Employees: admin only, and nobody deletes accounts.
        $cases['User / admin'] = [User::class, 'admin', ['viewAny', 'view', 'create', 'update']];
        $cases['User / storekeeper'] = [User::class, 'storekeeper', []];
        $cases['User / viewer'] = [User::class, 'viewer', []];

        return $cases;
    }

    private function record(string $model): object
    {
        return match ($model) {
            Product::class       => Product::factory()->create(),
            Batch::class         => Batch::factory()->create(),
            Customer::class      => Customer::factory()->create(),
            User::class          => User::factory()->create(),
            StockMovement::class => StockMovement::create([
                'product_id' => Product::factory()->create()->id, 'type' => 'addition',
                'quantity_before' => 0, 'quantity_after' => 1, 'quantity_change' => 1,
            ]),
        };
    }

    #[DataProvider('matrix')]
    public function test_policy_matrix(string $model, string $role, array $allowed): void
    {
        $user = User::factory()->create(['role' => $role]);
        $record = $this->record($model);
        $classLevel = ['viewAny', 'create', 'deleteAny', 'restoreAny', 'forceDeleteAny', 'reorder'];

        foreach (self::ABILITIES as $ability) {
            $target = in_array($ability, $classLevel, true) ? $model : $record;

            $this->assertSame(
                in_array($ability, $allowed, true),
                Gate::forUser($user)->allows($ability, $target),
                "{$role} / {$ability} / " . class_basename($model),
            );
        }
    }

    #[DataProvider('matrix')]
    public function test_inactive_users_and_unknown_roles_are_denied_everything(string $model, string $role, array $allowed): void
    {
        $record = $this->record($model);
        $inactive = User::factory()->inactive()->create(['role' => $role]);
        $unknown = User::factory()->create(['role' => 'superuser']);
        $blank = User::factory()->create(['role' => '']);

        foreach ([$inactive, $unknown, $blank] as $user) {
            foreach (self::ABILITIES as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, $record), "{$user->role} (active={$user->is_active}) / {$ability}");
                $this->assertFalse(Gate::forUser($user)->allows($ability, $model));
            }
        }
    }

    public function test_every_policy_declares_every_ability_filament_asks_for(): void
    {
        // Filament treats a missing policy method as "allowed".
        foreach ([Product::class, Batch::class, Customer::class, StockMovement::class, User::class] as $model) {
            $policy = Gate::getPolicyFor($model);
            $this->assertNotNull($policy, "no policy for {$model}");

            foreach (self::ABILITIES as $ability) {
                $this->assertTrue(method_exists($policy, $ability), $policy::class . " lacks {$ability}()");
            }
        }
    }

    public function test_an_admin_cannot_delete_even_their_own_or_another_admins_account(): void
    {
        $admin = $this->admin();

        $this->assertFalse($admin->can('delete', $admin));
        $this->assertFalse($admin->can('delete', $this->admin()));
        $this->assertFalse($admin->can('forceDelete', $this->viewer()));
    }

    public function test_role_helpers(): void
    {
        $admin = User::factory()->make(['role' => 'admin']);
        $keeper = User::factory()->make(['role' => 'storekeeper']);
        $viewer = User::factory()->make(['role' => 'viewer']);

        $this->assertSame([true, true], [$admin->isAdmin(), $admin->canManageStock()]);
        $this->assertSame([false, true], [$keeper->isAdmin(), $keeper->canManageStock()]);
        $this->assertSame([false, false], [$viewer->isAdmin(), $viewer->canManageStock()]);

        $this->assertTrue(User::factory()->make(['role' => ' Admin '])->isAdmin(), 'role check is case/space insensitive');
        $this->assertTrue($keeper->hasRole(['admin', 'storekeeper']));
        $this->assertFalse($keeper->hasRole([]));
        $this->assertFalse(User::factory()->make(['role' => 'admin', 'is_active' => false])->isAdmin());
        $this->assertFalse(User::factory()->make(['role' => null])->canManageStock());
    }

    public function test_role_and_is_active_cannot_be_mass_assigned(): void
    {
        $user = $this->viewer();

        $user->update(['role' => 'admin', 'is_active' => false, 'name' => 'New Name']);
        $created = User::create(['name' => 'X', 'email' => 'x@example.com', 'password' => 'secret-pass', 'role' => 'admin'])->fresh();

        $this->assertSame(['viewer', true, 'New Name'], [$user->fresh()->role, $user->fresh()->is_active, $user->fresh()->name]);
        $this->assertSame('storekeeper', $created->role);
    }

    public function test_inactive_user_cannot_access_the_panel(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertTrue($this->viewer()->canAccessPanel($panel));
        $this->assertFalse(User::factory()->admin()->inactive()->create()->canAccessPanel($panel));

        $inactive = User::factory()->admin()->inactive()->create();
        foreach (['/admin', '/admin/products', '/admin/employees', '/admin/stock-count', '/admin/profile'] as $url) {
            $this->actingAs($inactive)->get($url)->assertForbidden();
        }
    }

    public function test_inactive_user_cannot_sign_in_through_the_login_form(): void
    {
        $inactive = User::factory()->inactive()->create(['password' => 'correct-horse']);
        $active = User::factory()->create(['password' => 'correct-horse']);

        \Livewire\Livewire::test(\Filament\Auth\Pages\Login::class)
            ->fillForm(['email' => $inactive->email, 'password' => 'correct-horse'])
            ->call('authenticate')
            ->assertHasFormErrors(['email']);
        $this->assertGuest();

        \Livewire\Livewire::test(\Filament\Auth\Pages\Login::class)
            ->fillForm(['email' => $active->email, 'password' => 'correct-horse'])
            ->call('authenticate')
            ->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($active);
    }
}
