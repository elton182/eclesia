<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Igreja;
use App\Models\SuperAdmin;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanejamentoAnualTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private SuperAdmin $admin;

    private string $igrejaId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = SuperAdmin::query()->create([
            'name' => 'Admin',
            'email' => 'admin-planejamento@test.local',
            'password' => 'password',
        ]);

        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/admin/tenants', [
            'name' => 'Demo Planejamento',
            'slug' => 'demo-planejamento',
        ]);

        $response->assertCreated();
        $this->tenant = Tenant::query()->where('slug', 'demo-planejamento')->firstOrFail();

        tenancy()->initialize($this->tenant);
        $this->igrejaId = Igreja::query()->firstOrFail()->id;
        tenancy()->end();
    }

    protected function tearDown(): void
    {
        if (tenancy()->initialized) {
            tenancy()->end();
        }

        $this->deleteTenantDatabase($this->tenant->id);

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function tenantJson(string $method, string $uri, array $data = [])
    {
        return $this->withHeaders([
            'X-Tenant' => 'demo-planejamento',
            'X-Igreja' => $this->igrejaId,
        ])->json($method, $uri, $data);
    }

    private function actingAsRole(string $role, string $email): User
    {
        tenancy()->initialize($this->tenant);
        $user = User::query()->create([
            'name' => 'User '.$role,
            'email' => $email,
            'password' => 'password',
            'is_active' => true,
        ]);
        setPermissionsTeamId($this->igrejaId);
        $user->assignRole($role);
        setPermissionsTeamId(null);
        tenancy()->end();

        Auth::forgetGuards();
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * @return array{anual: array<string, mixed>, pastoral: array<string, mixed>, local: array<string, mixed>, pastoralB: array<string, mixed>}
     */
    private function seedBase(): array
    {
        Sanctum::actingAs($this->admin);

        $local = $this->tenantJson('POST', '/api/v1/calendario/locais', [
            'nome' => 'Salão Paroquial',
            'ordem' => 1,
        ])->assertCreated()->json('data');

        $pastoral = $this->tenantJson('POST', '/api/v1/pastorais', [
            'nome' => 'Pastoral A',
        ])->assertCreated()->json('data');

        $pastoralB = $this->tenantJson('POST', '/api/v1/pastorais', [
            'nome' => 'Pastoral B',
        ])->assertCreated()->json('data');

        $anual = $this->tenantJson('POST', '/api/v1/planejamento/anuais', [
            'ano' => 2026,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'rascunho')
            ->json('data');

        return compact('anual', 'pastoral', 'local', 'pastoralB');
    }

    public function test_nao_autenticado_retorna_401(): void
    {
        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withHeaders([
            'X-Tenant' => 'demo-planejamento',
            'X-Igreja' => $this->igrejaId,
        ])->getJson('/api/v1/planejamento/anuais')->assertUnauthorized();
    }

    public function test_sem_permissao_retorna_403(): void
    {
        $this->actingAsRole('lider-equipe', 'lider-sem-plan@test.local');

        $this->tenantJson('GET', '/api/v1/planejamento/anuais')->assertForbidden();
    }

    public function test_ano_duplicado_422(): void
    {
        $this->seedBase();

        $this->tenantJson('POST', '/api/v1/planejamento/anuais', [
            'ano' => 2026,
        ])->assertStatus(422);
    }

    public function test_transicoes_status_e_pdf(): void
    {
        $base = $this->seedBase();
        $id = $base['anual']['id'];

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$id.'/status', [
            'status' => 'fechado',
        ])->assertStatus(422);

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$id.'/status', [
            'status' => 'coleta',
        ])->assertOk()->assertJsonPath('data.status', 'coleta');

        // Agenda exige mês
        $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$id.'/pdf?tipo=agenda')
            ->assertStatus(422);

        $agenda = $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$id.'/pdf?tipo=agenda&mes=3')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $agenda->getContent());

        // Antes do PDF de links, nenhum token gerado
        $tokensAntes = collect(
            $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$id.'/pastorais/tokens')
                ->assertOk()
                ->json('data')
        )->filter(fn ($t) => ($t['ativo'] ?? false) && ! empty($t['token']));
        $this->assertCount(0, $tokensAntes);

        // PDF links: cria tokens faltantes + tabela Pastoral | QR
        $linksPdf = $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$id.'/pdf?tipo=links')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $pdfBin = $linksPdf->getContent();
        $this->assertStringStartsWith('%PDF', $pdfBin);
        // Anotação /URI deve preservar hífen do tenant (quebra de linha no texto não pode corromper o clique)
        $this->assertMatchesRegularExpression(
            '#/URI\s*\([^)]*tenant=demo-planejamento[^)]*\)#',
            $pdfBin
        );

        $tokensDepois = collect(
            $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$id.'/pastorais/tokens')
                ->assertOk()
                ->json('data')
        )->keyBy('pastoral_id');
        $this->assertTrue($tokensDepois[$base['pastoral']['id']]['ativo'] ?? false);
        $this->assertNotEmpty($tokensDepois[$base['pastoral']['id']]['token'] ?? null);
        $this->assertTrue($tokensDepois[$base['pastoralB']['id']]['ativo'] ?? false);
        $this->assertNotEmpty($tokensDepois[$base['pastoralB']['id']]['token'] ?? null);

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$id.'/status', [
            'status' => 'revisao',
        ])->assertOk()->assertJsonPath('data.status', 'revisao');

        $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$id.'/pdf?tipo=agenda&mes=10')
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$id.'/status', [
            'status' => 'fechado',
        ])->assertOk()->assertJsonPath('data.status', 'fechado');

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$id.'/status', [
            'status' => 'revisao',
        ])->assertOk()->assertJsonPath('data.status', 'revisao');
    }

    public function test_coordenador_escopo_coleta_conflitos_e_fechado(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralA = $base['pastoral'];
        $pastoralB = $base['pastoralB'];
        $local = $base['local'];

        $coord = $this->actingAsRole('coordenador-pastoral', 'coord-plan@test.local');

        tenancy()->initialize($this->tenant);
        $pastoralModel = \App\Models\Pastoral::query()->findOrFail($pastoralA['id']);
        $pastoralModel->membros()->attach($coord->id, ['papel' => 'coordenador']);
        tenancy()->end();

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        Sanctum::actingAs($coord);

        // Pastoral alheia → 403
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralB['id'],
            'titulo' => 'Evento B',
            'data_inicio' => '2026-03-10',
            'hora_inicio' => '19:00',
            'local_ids' => [$local['id']],
        ])->assertForbidden();

        $eventoA = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralA['id'],
            'titulo' => 'Encontro A',
            'data_inicio' => '2026-03-10',
            'hora_inicio' => '19:00',
            'hora_fim' => '21:00',
            'local_ids' => [$local['id']],
            'recorrencia_texto' => 'toda 1ª terça',
        ])->assertCreated()
            ->assertJsonPath('data.status_solicitacao', 'proposta')
            ->json('data');

        $this->assertArrayNotHasKey('recorrencia_texto', $eventoA);

        // Gestor cria evento conflitante
        Sanctum::actingAs($this->admin);
        $conflito = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralB['id'],
            'titulo' => 'Encontro B',
            'data_inicio' => '2026-03-10',
            'hora_inicio' => '20:00',
            'hora_fim' => '22:00',
            'local_ids' => [$local['id']],
        ])->assertCreated()
            ->json('data');

        $this->assertNotEmpty($conflito['conflitos']);
        $this->assertSame($eventoA['id'], $conflito['conflitos'][0]['id']);

        // Evento só com local_texto não gera conflito automático
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralB['id'],
            'titulo' => 'Externo',
            'data_inicio' => '2026-03-10',
            'hora_inicio' => '20:00',
            'local_texto' => 'Casa de retiro',
        ])->assertCreated()
            ->assertJsonPath('data.conflitos', []);

        // Revisão: coordenador só edita se ajuste_solicitado
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'revisao',
        ])->assertOk();

        Sanctum::actingAs($coord);
        $this->tenantJson('PATCH', '/api/v1/planejamento/eventos/'.$eventoA['id'], [
            'titulo' => 'Tentativa',
        ])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->tenantJson('PATCH', '/api/v1/planejamento/eventos/'.$eventoA['id'], [
            'status_solicitacao' => 'ajuste_solicitado',
            'motivo_ajuste' => 'Mudar horário',
        ])->assertOk();

        Sanctum::actingAs($coord);
        $this->tenantJson('PATCH', '/api/v1/planejamento/eventos/'.$eventoA['id'], [
            'titulo' => 'Encontro A ajustado',
            'hora_inicio' => '18:00',
            'hora_fim' => '20:00',
            'local_ids' => [$local['id']],
        ])->assertOk()
            ->assertJsonPath('data.titulo', 'Encontro A ajustado')
            ->assertJsonPath('data.status_solicitacao', 'proposta');

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'fechado',
        ])->assertOk();

        Sanctum::actingAs($coord);
        $this->tenantJson('PATCH', '/api/v1/planejamento/eventos/'.$eventoA['id'], [
            'titulo' => 'Bloqueado',
        ])->assertForbidden();

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralA['id'],
            'titulo' => 'Novo fechado',
            'data_inicio' => '2026-04-01',
            'local_texto' => 'Externo',
        ])->assertForbidden();
    }

    public function test_evento_exige_local_ou_texto(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Sem local',
            'data_inicio' => '2026-05-01',
        ])->assertStatus(422);
    }

    public function test_anual_consolidado_visivel_em_qualquer_igreja_do_tenant(): void
    {
        $base = $this->seedBase();

        tenancy()->initialize($this->tenant);
        $outra = Igreja::query()->create([
            'nome' => 'Comunidade B',
            'tipo' => 'comunidade',
        ]);
        $outraId = $outra->id;
        tenancy()->end();

        Sanctum::actingAs($this->admin);

        // SPEC-039: listagem consolidada — X-Igreja não esconde o anual
        $listOutra = $this->withHeaders([
            'X-Tenant' => 'demo-planejamento',
            'X-Igreja' => $outraId,
        ])->getJson('/api/v1/planejamento/anuais')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $listOutra);
        $this->assertSame($base['anual']['id'], $listOutra[0]['id']);

        $this->withHeaders([
            'X-Tenant' => 'demo-planejamento',
            'X-Igreja' => $outraId,
        ])->getJson('/api/v1/planejamento/anuais/'.$base['anual']['id'])
            ->assertOk()
            ->assertJsonPath('data.id', $base['anual']['id']);

        // Segundo anual no mesmo ano → 422
        $this->tenantJson('POST', '/api/v1/planejamento/anuais', [
            'ano' => 2026,
        ])->assertStatus(422);
    }

    public function test_evento_exige_igreja_e_pastoral_da_mesma_igreja(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        tenancy()->initialize($this->tenant);
        $comunidade = Igreja::query()->create([
            'nome' => 'Comunidade X',
            'tipo' => 'comunidade',
        ]);
        $comunidadeId = $comunidade->id;
        tenancy()->end();

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        // pastoral da matriz + igreja comunidade → 422
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $comunidadeId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Cruzado',
            'data_inicio' => '2026-06-01',
            'local_texto' => 'Salão',
        ])->assertStatus(422)->assertJsonValidationErrors('pastoral_id');

        // sem igreja_id → 422
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Sem igreja',
            'data_inicio' => '2026-06-02',
            'local_texto' => 'Salão',
        ])->assertStatus(422)->assertJsonValidationErrors('igreja_id');

        $ok = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Na matriz',
            'data_inicio' => '2026-06-03',
            'local_texto' => 'Salão',
        ])->assertCreated()->json('data');

        $this->assertSame($this->igrejaId, $ok['igreja_id']);
    }

    public function test_coordenador_ve_global_em_listagem(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoralB']['id'],
            'titulo' => 'Global B',
            'data_inicio' => '2026-06-01',
            'local_texto' => 'Rua X',
        ])->assertCreated();

        $coord = $this->actingAsRole('coordenador-pastoral', 'coord-global@test.local');
        tenancy()->initialize($this->tenant);
        \App\Models\Pastoral::query()->findOrFail($base['pastoral']['id'])
            ->membros()->attach($coord->id, ['papel' => 'coordenador']);
        tenancy()->end();

        Sanctum::actingAs($coord);
        $eventos = $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/eventos')
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $eventos);
        $this->assertSame('Global B', $eventos[0]['titulo']);
    }

    public function test_links_pastorais_persistem_e_podem_ser_listados(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralId = $base['pastoral']['id'];
        $pastoralBId = $base['pastoralB']['id'];

        Sanctum::actingAs($this->admin);
        $plain = $this->tenantJson(
            'POST',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralId.'/token'
        )->assertCreated()->json('token');

        $this->tenantJson(
            'POST',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralBId.'/token'
        )->assertCreated();
        $this->tenantJson(
            'DELETE',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralBId.'/token'
        )->assertNoContent();

        $lista = collect(
            $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/tokens')
                ->assertOk()
                ->json('data')
        )->keyBy('pastoral_id');

        $this->assertSame($plain, $lista[$pastoralId]['token']);
        $this->assertTrue($lista[$pastoralId]['ativo']);
        $this->assertFalse($lista[$pastoralBId]['ativo']);
        $this->assertNull($lista[$pastoralBId]['token']);
        $this->assertArrayNotHasKey('token_hash', $lista[$pastoralId]);

        tenancy()->initialize($this->tenant);
        $raw = \Illuminate\Support\Facades\DB::table('planejamento_pastoral_tokens')
            ->where('pastoral_id', $pastoralId)
            ->value('token_encrypted');
        tenancy()->end();
        $this->assertNotSame($plain, $raw);

        $this->actingAsRole('coordenador-pastoral', 'coord-tokens@test.local');
        $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/tokens')
            ->assertForbidden();
    }

    public function test_link_publico_pastoral_coleta(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralId = $base['pastoral']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $created = $this->tenantJson(
            'POST',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralId.'/token'
        )->assertCreated()
            ->json();

        $plain = $created['token'] ?? $created['data']['token'] ?? null;
        $this->assertNotEmpty($plain);

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain)
            ->assertOk()
            ->assertJsonPath('data.pastoral_id', $pastoralId)
            ->assertJsonPath('data.status', 'coleta')
            ->assertJsonPath('data.modo', 'pastoral');

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Via link',
                'data_inicio' => '2026-04-15',
                'hora_inicio' => '19:00',
                'local_texto' => 'Salão',
            ])
            ->assertCreated()
            ->assertJsonPath('data.titulo', 'Via link')
            ->assertJsonPath('data.pastoral_id', $pastoralId)
            ->assertJsonPath('data.status_solicitacao', 'proposta');

        $lista = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos')
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $lista);

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'revisao',
        ])->assertOk();

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Depois da coleta',
                'data_inicio' => '2026-04-16',
                'local_texto' => 'Salão',
            ])
            ->assertStatus(422);
    }

    public function test_link_publico_edita_e_remove_evento_na_coleta(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralId = $base['pastoral']['id'];
        $pastoralB = $base['pastoralB']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $plain = $this->tenantJson(
            'POST',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralId.'/token'
        )->assertCreated()
            ->json('token');
        $this->assertNotEmpty($plain);

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $evento = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Original',
                'data_inicio' => '2026-05-10',
                'hora_inicio' => '19:00',
                'local_texto' => 'Salão',
            ])
            ->assertCreated()
            ->json('data');

        $atualizado = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->patchJson('/api/v1/public/planejamento/'.$plain.'/eventos/'.$evento['id'], [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Atualizado',
                'data_inicio' => '2026-05-11',
                'hora_inicio' => '20:00',
                'hora_fim' => '22:00',
                'local_texto' => 'Capela',
                'observacoes' => 'Obs pública',
            ])
            ->assertOk()
            ->assertJsonPath('data.titulo', 'Atualizado')
            ->assertJsonPath('data.data_inicio', '2026-05-11')
            ->assertJsonPath('data.observacoes', 'Obs pública')
            ->json('data');

        $this->assertSame($pastoralId, $atualizado['pastoral_id']);

        Sanctum::actingAs($this->admin);
        $outro = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralB,
            'titulo' => 'Outra pastoral',
            'data_inicio' => '2026-05-12',
            'local_texto' => 'Externo',
        ])->assertCreated()->json('data');

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->patchJson('/api/v1/public/planejamento/'.$plain.'/eventos/'.$outro['id'], [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Hack',
                'data_inicio' => '2026-05-12',
                'local_texto' => 'Externo',
            ])
            ->assertNotFound();

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->deleteJson('/api/v1/public/planejamento/'.$plain.'/eventos/'.$evento['id'])
            ->assertNoContent();

        $lista = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos')
            ->assertOk()
            ->json('data');
        $this->assertCount(0, $lista);

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'revisao',
        ])->assertOk();

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->deleteJson('/api/v1/public/planejamento/'.$plain.'/eventos/'.$outro['id'])
            ->assertNotFound();
    }

    public function test_link_publico_edita_ajuste_solicitado_em_revisao(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralId = $base['pastoral']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $plain = $this->tenantJson(
            'POST',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralId.'/token'
        )->assertCreated()->json('token');

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();
        $evento = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Para ajustar',
                'data_inicio' => '2026-06-01',
                'local_texto' => 'Salão',
            ])
            ->assertCreated()
            ->json('data');

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'revisao',
        ])->assertOk();
        $this->tenantJson('PATCH', '/api/v1/planejamento/eventos/'.$evento['id'], [
            'status_solicitacao' => 'ajuste_solicitado',
            'motivo_ajuste' => 'Mudar horário',
        ])->assertOk();

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->patchJson('/api/v1/public/planejamento/'.$plain.'/eventos/'.$evento['id'], [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Ajustado',
                'data_inicio' => '2026-06-02',
                'hora_inicio' => '18:00',
                'local_texto' => 'Salão',
            ])
            ->assertOk()
            ->assertJsonPath('data.titulo', 'Ajustado')
            ->assertJsonPath('data.status_solicitacao', 'proposta')
            ->assertJsonPath('data.motivo_ajuste', null);

        Sanctum::actingAs($this->admin);
        $confirmado = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralId,
            'titulo' => 'Já confirmado',
            'data_inicio' => '2026-06-10',
            'local_texto' => 'Salão',
            'status_solicitacao' => 'confirmado',
        ])->assertCreated()->json('data');

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();
        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->patchJson('/api/v1/public/planejamento/'.$plain.'/eventos/'.$confirmado['id'], [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Não pode',
                'data_inicio' => '2026-06-10',
                'local_texto' => 'Salão',
            ])
            ->assertStatus(422);
    }

    public function test_token_generico_gestor_gera_consulta_revoga(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);

        $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertOk()
            ->assertJsonPath('data', null);

        $created = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertCreated()
            ->json();

        $plain = $created['token'] ?? $created['data']['token'] ?? null;
        $this->assertNotEmpty($plain);
        $this->assertTrue($created['data']['ativo'] ?? false);

        $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertOk()
            ->assertJsonPath('data.token', $plain)
            ->assertJsonPath('data.ativo', true);

        $this->tenantJson('DELETE', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertNoContent();

        $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertOk()
            ->assertJsonPath('data.ativo', false)
            ->assertJsonPath('data.token', null);

        $this->actingAsRole('coordenador-pastoral', 'coord-gen@test.local');
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertForbidden();
    }

    public function test_link_publico_generico_coleta_e_cria_pastoral(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralAId = $base['pastoral']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $pastoralAId,
            'titulo' => 'Só da A',
            'data_inicio' => '2026-05-01',
            'local_texto' => 'Salão',
        ])->assertCreated();

        $plain = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/token-generico')
            ->assertCreated()
            ->json('token');
        $this->assertNotEmpty($plain);

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain)
            ->assertOk()
            ->assertJsonPath('data.modo', 'generico')
            ->assertJsonPath('data.status', 'coleta')
            ->assertJsonPath('data.pastoral_id', null);

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos')
            ->assertStatus(422);

        $listaVazia = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos?pastoral_nome='.urlencode('Nova Pastoral'))
            ->assertOk()
            ->json('data');
        $this->assertCount(0, $listaVazia);

        tenancy()->initialize($this->tenant);
        $countBefore = \App\Models\Pastoral::query()->count();
        tenancy()->end();

        $created = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'pastoral_nome' => 'Nova Pastoral',
                'titulo' => 'Via genérico',
                'data_inicio' => '2026-05-10',
                'hora_inicio' => '20:00',
                'local_texto' => 'Capela',
            ])
            ->assertCreated()
            ->assertJsonPath('data.titulo', 'Via genérico')
            ->assertJsonPath('data.status_solicitacao', 'proposta')
            ->assertJsonPath('pastoral_criada', true)
            ->json();

        $novaPastoralId = $created['data']['pastoral_id'] ?? null;
        $this->assertNotEmpty($novaPastoralId);
        $this->assertNotSame($pastoralAId, $novaPastoralId);

        tenancy()->initialize($this->tenant);
        $this->assertSame($countBefore + 1, \App\Models\Pastoral::query()->count());
        $nova = \App\Models\Pastoral::query()->findOrFail($novaPastoralId);
        $this->assertSame('Nova Pastoral', $nova->nome);
        $this->assertTrue($nova->ativa);
        $this->assertFalse($nova->publicado_no_site);
        tenancy()->end();

        $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'pastoral_nome' => 'nova pastoral',
                'titulo' => 'Segundo evento',
                'data_inicio' => '2026-05-11',
                'local_texto' => 'Capela',
            ])
            ->assertCreated()
            ->assertJsonPath('pastoral_criada', false)
            ->assertJsonPath('data.pastoral_id', $novaPastoralId);

        $lista = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos?pastoral_nome='.urlencode('NOVA PASTORAL'))
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $lista);
        foreach ($lista as $ev) {
            $this->assertSame($novaPastoralId, $ev['pastoral_id']);
        }

        $listaA = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos?pastoral_nome='.urlencode('Pastoral A'))
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $listaA);
        $this->assertSame('Só da A', $listaA[0]['titulo']);
    }

    public function test_create_autenticado_repetir_semanal_expande_ate_fim_do_ano(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        // 2026-11-02 é segunda → até 2026-12-28 = 9 ocorrências
        $resp = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Reunião semanal',
            'data_inicio' => '2026-11-02',
            'hora_inicio' => '19:00',
            'hora_fim' => '20:00',
            'local_texto' => 'Salão',
            'repetir' => 'semanal',
        ])->assertCreated();

        $this->assertSame(9, $resp->json('criados'));
        $data = $resp->json('data');
        $this->assertIsArray($data);
        $this->assertCount(9, $data);
        $this->assertSame('2026-11-02', $data[0]['data_inicio']);
        $this->assertSame('2026-12-28', $data[8]['data_inicio']);

        $lista = $this->tenantJson('GET', '/api/v1/planejamento/anuais/'.$anualId.'/eventos')
            ->assertOk()
            ->json('data');
        $this->assertCount(9, $lista);
    }

    public function test_create_autenticado_repetir_mensal_preserva_duracao(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $resp = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Retiro mensal',
            'data_inicio' => '2026-10-15',
            'data_fim' => '2026-10-17',
            'local_texto' => 'Casa de retiro',
            'repetir' => 'mensal',
        ])->assertCreated();

        $this->assertSame(3, $resp->json('criados'));
        $data = $resp->json('data');
        $this->assertSame([
            ['inicio' => '2026-10-15', 'fim' => '2026-10-17'],
            ['inicio' => '2026-11-15', 'fim' => '2026-11-17'],
            ['inicio' => '2026-12-15', 'fim' => '2026-12-17'],
        ], array_map(fn ($e) => [
            'inicio' => $e['data_inicio'],
            'fim' => $e['data_fim'],
        ], $data));
    }

    public function test_create_sem_repetir_mantem_shape_objeto(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $resp = $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'Único',
            'data_inicio' => '2026-05-01',
            'local_texto' => 'Salão',
        ])->assertCreated();

        $this->assertIsArray($resp->json('data'));
        $this->assertArrayHasKey('id', $resp->json('data'));
        $this->assertArrayNotHasKey('criados', $resp->json());
        $this->assertSame('Único', $resp->json('data.titulo'));
    }

    public function test_repetir_invalido_422(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/eventos', [
            'igreja_id' => $this->igrejaId,
            'pastoral_id' => $base['pastoral']['id'],
            'titulo' => 'X',
            'data_inicio' => '2026-05-01',
            'local_texto' => 'Salão',
            'repetir' => 'diario',
        ])->assertStatus(422)->assertJsonValidationErrors('repetir');
    }

    public function test_link_publico_repetir_mensal(): void
    {
        $base = $this->seedBase();
        $anualId = $base['anual']['id'];
        $pastoralId = $base['pastoral']['id'];

        Sanctum::actingAs($this->admin);
        $this->tenantJson('POST', '/api/v1/planejamento/anuais/'.$anualId.'/status', [
            'status' => 'coleta',
        ])->assertOk();

        $plain = $this->tenantJson(
            'POST',
            '/api/v1/planejamento/anuais/'.$anualId.'/pastorais/'.$pastoralId.'/token'
        )->assertCreated()->json('token');

        Auth::forgetGuards();
        $this->app['auth']->forgetGuards();

        $resp = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->postJson('/api/v1/public/planejamento/'.$plain.'/eventos', [
                'igreja_id' => $this->igrejaId,
                'titulo' => 'Via link mensal',
                'data_inicio' => '2026-11-10',
                'local_texto' => 'Salão',
                'repetir' => 'mensal',
            ])
            ->assertCreated();

        $this->assertSame(2, $resp->json('criados'));
        $this->assertCount(2, $resp->json('data'));
        $this->assertSame('proposta', $resp->json('data.0.status_solicitacao'));

        $lista = $this->withHeader('X-Tenant', 'demo-planejamento')
            ->getJson('/api/v1/public/planejamento/'.$plain.'/eventos')
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $lista);
    }
}
