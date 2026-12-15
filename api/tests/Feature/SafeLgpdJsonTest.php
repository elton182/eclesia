<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Igreja;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use ESolution\DBEncryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SafeLgpdJsonTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private string $igrejaId;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $platform = SuperAdmin::query()->create([
            'name' => 'Admin',
            'email' => 'platform-lgpd-json@test.local',
            'password' => 'password',
        ]);

        Sanctum::actingAs($platform);

        $response = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Paróquia LGPD JSON',
            'slug' => 'paroquia-lgpd-json',
        ]);
        $response->assertCreated();
        $this->tenant = Tenant::query()->where('slug', 'paroquia-lgpd-json')->firstOrFail();

        $this->tenant->run(function (): void {
            $this->igrejaId = Igreja::query()->firstOrFail()->id;
            $this->admin = User::findByEmail('admin@paroquia-lgpd-json.local');
            $this->assertNotNull($this->admin);
            setPermissionsTeamId($this->igrejaId);
            if (! $this->admin->hasRole('admin-tenant')) {
                $this->admin->assignRole('admin-tenant');
            }
            setPermissionsTeamId(null);
        });

        Auth::forgetGuards();
        Sanctum::actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }
        $this->deleteTenantDatabase($this->tenant->id);
        parent::tearDown();
    }

    public function test_listagem_users_com_ciphertext_invalido_nao_quebra_json(): void
    {
        $this->tenant->run(function (): void {
            DB::table('users')->where('id', $this->admin->id)->update([
                'name' => 'ciphertext-invalido',
            ]);
            $this->admin->refresh();
            $this->assertNull($this->admin->name);
        });

        $this->withHeaders([
            'X-Tenant' => 'paroquia-lgpd-json',
            'X-Igreja' => $this->igrejaId,
        ])->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonMissingPath('message'); // sem 500 / exception envelope

        $payload = $this->withHeaders([
            'X-Tenant' => 'paroquia-lgpd-json',
            'X-Igreja' => $this->igrejaId,
        ])->getJson('/api/v1/users')->json();

        $this->assertIsArray($payload['data'] ?? null);
        $row = collect($payload['data'])->firstWhere('id', $this->admin->ulid);
        $this->assertNotNull($row);
        $this->assertNull($row['name']);
    }

    public function test_listagem_users_com_nome_latin1_criptografado_responde_utf8(): void
    {
        $latin1 = mb_convert_encoding('José da Silva', 'ISO-8859-1', 'UTF-8');
        $this->assertFalse(mb_check_encoding($latin1, 'UTF-8'));

        $this->tenant->run(function () use ($latin1): void {
            DB::table('users')->where('id', $this->admin->id)->update([
                'name' => Encrypter::encrypt($latin1),
            ]);
            $this->admin->refresh();
            $this->assertSame('José da Silva', $this->admin->name);
        });

        $this->withHeaders([
            'X-Tenant' => 'paroquia-lgpd-json',
            'X-Igreja' => $this->igrejaId,
        ])->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonFragment(['name' => 'José da Silva']);
    }
}
