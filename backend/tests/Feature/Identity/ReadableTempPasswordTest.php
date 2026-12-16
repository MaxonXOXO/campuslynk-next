<?php

declare(strict_types=1);

use App\Core\Tenancy\Services\TenantProvisioner;
use App\Core\Tenancy\TenantContext;
use App\Modules\Identity\Actions\ChangePasswordAction;
use App\Modules\Identity\Actions\CreateUserAction;
use App\Modules\Identity\Actions\LoginAction;
use App\Modules\Identity\Actions\ResetUserPasswordAction;
use App\Modules\Identity\Exceptions\AuthenticationException;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RoleAssignment;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rules\PasswordPolicyRule;
use App\Modules\Identity\Services\TemporaryPasswordIssuer;
use App\Modules\Organisation\Database\Seeders\TenantBaselineSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Tenancy\TenancyTestHelper;

uses(TenancyTestHelper::class);

beforeEach(function (): void {
    $this->purgeAllTenantDatabases();
});

afterEach(function (): void {
    $this->purgeAllTenantDatabases();
});

it('generates 12-char grouped passwords without confusable characters and with sane distribution', function (): void {
    $issuer = app(TemporaryPasswordIssuer::class);
    $alphabet = TemporaryPasswordIssuer::READABLE_ALPHABET;
    $excluded = ['0', 'O', '1', 'I', 'L', '5', 'S', '2', 'Z', '8', 'B'];

    foreach ($excluded as $ch) {
        expect($alphabet)->not->toContain($ch);
    }

    $counts = array_fill_keys(str_split($alphabet), 0);
    $samples = 1000;

    for ($i = 0; $i < $samples; $i++) {
        $pw = $issuer->generatePassword();
        expect($pw)->toMatch('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/');

        $canonical = str_replace('-', '', $pw);
        expect(strlen($canonical))->toBe(12);

        foreach (str_split($canonical) as $ch) {
            expect($alphabet)->toContain($ch);
            $counts[$ch]++;
        }
    }

    // Every character in the alphabet appears, and no single char dominates (> 15% of 12,000 chars)
    $totalChars = $samples * 12;
    foreach ($counts as $char => $count) {
        expect($count)->toBeGreaterThan(0, "Character {$char} never appeared")
            ->and($count / $totalChars)->toBeLessThan(0.15);
    }
});

it('normalises temporary passwords on login and change-password, and stops normalising after password change', function (): void {
    config(['app_profile.deploy_profile' => 'cloud']);
    $tenant = app(TenantProvisioner::class)->provision('tenant_readable_pw', 'Readable Poly', 'readable.test', 'cloud');
    app(TenantContext::class)->setTenant($tenant);
    app(TenantBaselineSeeder::class)->run();

    $creator = User::query()->create([
        'type' => 'staff',
        'name' => 'Admin Creator',
        'email' => 'admin@readable.test',
        'password' => Hash::make('AdminPass!2026'),
        'status' => 'active',
        'must_change_password' => false,
    ]);
    $superAdminRole = Role::query()->where('key', 'super_admin')->firstOrFail();
    RoleAssignment::query()->create([
        'user_id' => $creator->id,
        'role_id' => $superAdminRole->id,
        'scope_type' => 'tenant',
        'scope_id' => $tenant->id,
        'scope_label' => 'root',
        'is_singleton' => $superAdminRole->is_singleton,
        'valid_from' => now()->subDay(),
        'is_active' => true,
    ]);

    /** @var CreateUserAction $createUser */
    $createUser = app(CreateUserAction::class);
    $created = $createUser->execute($creator, [
        'type' => 'staff',
        'name' => 'Staff Member',
        'email' => 'staff@readable.test',
    ]);

    $displayPw = (string) $created->temporaryPassword;
    expect($displayPw)->toMatch('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/');

    // Generated password passes PasswordPolicyRule (canonical & display)
    $rule = app(PasswordPolicyRule::class);
    $ruleFailed = false;
    $rule->validate('password', str_replace('-', '', $displayPw), function () use (&$ruleFailed): void {
        $ruleFailed = true;
    });
    expect($ruleFailed)->toBeFalse();

    /** @var LoginAction $login */
    $login = app(LoginAction::class);

    // 1. Login works with hyphens, spaces, and lowercase
    $resHyphens = $login->execute('staff@readable.test', $displayPw, 'dev-1', 'web', '127.0.0.1');
    expect($resHyphens['user']->id)->toBe($created->user->id);

    $lowerWithSpaces = strtolower(str_replace('-', ' ', $displayPw));
    $resSpacesLower = $login->execute('staff@readable.test', $lowerWithSpaces, 'dev-2', 'web', '127.0.0.1');
    expect($resSpacesLower['user']->id)->toBe($created->user->id);

    $canonicalLower = strtolower(str_replace('-', '', $displayPw));
    $resCanonical = $login->execute('staff@readable.test', $canonicalLower, 'dev-3', 'web', '127.0.0.1');
    expect($resCanonical['user']->id)->toBe($created->user->id);

    // 2. Wrong password fails
    expect(fn () => $login->execute('staff@readable.test', 'AAAA-CCCC-DDDD', 'dev-4', 'web', '127.0.0.1'))
        ->toThrow(AuthenticationException::class);

    // 3. ChangePasswordAction normalises current_password while must_change_password = true
    /** @var ChangePasswordAction $changePw */
    $changePw = app(ChangePasswordAction::class);
    $changePw->execute($created->user->fresh(), $lowerWithSpaces, 'MyRealPass#2026', '127.0.0.1');

    // 4. After password change (must_change_password = false), normalisation is NOT applied
    expect(fn () => $login->execute('staff@readable.test', 'myrealpass#2026', 'dev-5', 'web', '127.0.0.1'))
        ->toThrow(AuthenticationException::class);
    expect(fn () => $login->execute('staff@readable.test', 'MyReal Pass#2026', 'dev-6', 'web', '127.0.0.1'))
        ->toThrow(AuthenticationException::class);

    $resReal = $login->execute('staff@readable.test', 'MyRealPass#2026', 'dev-7', 'web', '127.0.0.1');
    expect($resReal['user']->must_change_password)->toBeFalse();

    // 5. ResetUserPasswordAction issues a new grouped password and stores zero plaintext in audit/activity logs
    /** @var ResetUserPasswordAction $resetAction */
    $resetAction = app(ResetUserPasswordAction::class);
    $resetRes = $resetAction->execute($creator, $created->user->fresh());
    $resetPw = $resetRes->temporaryPassword;
    expect($resetPw)->toMatch('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/');

    $resAfterReset = $login->execute('staff@readable.test', strtolower(str_replace('-', ' ', $resetPw)), 'dev-8', 'web', '127.0.0.1');
    expect($resAfterReset['user']->must_change_password)->toBeTrue();

    $auditDump = json_encode(DB::connection('tenant')->table('db_audit_events')->get()->all());
    $activityDump = json_encode(DB::connection('tenant')->table('activity_log')->get()->all());
    expect((string) $auditDump)->not->toContain($displayPw)
        ->and((string) $auditDump)->not->toContain(str_replace('-', '', $displayPw))
        ->and((string) $auditDump)->not->toContain($resetPw)
        ->and((string) $activityDump)->not->toContain($displayPw)
        ->and((string) $activityDump)->not->toContain($resetPw);
});
