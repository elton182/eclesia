<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SPEC-039 / ADR-0010: 1 planejamento anual por ano; evento.igreja_id.
 *
 * MySQL: o unique (igreja_id, ano) costuma ser o índice que sustenta a FK de igreja_id —
 * dropUnique sem dropar a FK antes falha com erro 1553.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('planejamento_eventos') || ! Schema::hasTable('planejamento_anuais')) {
            return;
        }

        if (! Schema::hasColumn('planejamento_eventos', 'igreja_id')) {
            Schema::table('planejamento_eventos', function (Blueprint $table) {
                $table->foreignUlid('igreja_id')
                    ->nullable()
                    ->after('planejamento_anual_id')
                    ->constrained('igrejas')
                    ->cascadeOnDelete();
            });
        }

        foreach (DB::table('planejamento_eventos')->whereNull('igreja_id')->cursor() as $evento) {
            $igrejaId = DB::table('planejamento_anuais')
                ->where('id', $evento->planejamento_anual_id)
                ->value('igreja_id');
            if (is_string($igrejaId) && $igrejaId !== '') {
                DB::table('planejamento_eventos')
                    ->where('id', $evento->id)
                    ->update(['igreja_id' => $igrejaId]);
            }
        }

        $this->mergeAnuaisPorAno();

        $ancoraId = $this->resolveAncoraId();
        if ($ancoraId !== null) {
            DB::table('planejamento_anuais')->update(['igreja_id' => $ancoraId]);
            DB::table('planejamento_eventos')
                ->whereNull('igreja_id')
                ->update(['igreja_id' => $ancoraId]);
        }

        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('planejamento_eventos', function (Blueprint $table) {
                $table->ulid('igreja_id')->nullable(false)->change();
            });
        }

        $this->replaceAnualUniqueConstraint();
    }

    public function down(): void
    {
        if (! Schema::hasTable('planejamento_anuais')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();

        if ($driver !== 'sqlite' && $this->hasForeignOnColumns('planejamento_anuais', ['igreja_id'])) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->dropForeign(['igreja_id']);
            });
        }

        if ($this->hasIndexNamed('planejamento_anuais', 'planejamento_anuais_ano_unique')) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->dropUnique(['ano']);
            });
        }

        if (! $this->hasIndexNamed('planejamento_anuais', 'planejamento_anuais_igreja_id_ano_unique')) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->unique(['igreja_id', 'ano']);
            });
        }

        if ($driver !== 'sqlite' && ! $this->hasForeignOnColumns('planejamento_anuais', ['igreja_id'])) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->foreign('igreja_id')
                    ->references('id')
                    ->on('igrejas')
                    ->cascadeOnDelete();
            });
        }

        if (Schema::hasColumn('planejamento_eventos', 'igreja_id')) {
            Schema::table('planejamento_eventos', function (Blueprint $table) {
                $table->dropForeign(['igreja_id']);
                $table->dropColumn('igreja_id');
            });
        }
    }

    /**
     * Troca unique (igreja_id, ano) → unique (ano), preservando a FK de igreja_id no MySQL.
     */
    private function replaceAnualUniqueConstraint(): void
    {
        if ($this->hasIndexNamed('planejamento_anuais', 'planejamento_anuais_ano_unique')
            && ! $this->hasIndexNamed('planejamento_anuais', 'planejamento_anuais_igreja_id_ano_unique')) {
            return;
        }

        $driver = Schema::getConnection()->getDriverName();
        $hadForeign = $driver !== 'sqlite'
            && $this->hasForeignOnColumns('planejamento_anuais', ['igreja_id']);

        if ($hadForeign) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->dropForeign(['igreja_id']);
            });
        }

        if ($this->hasIndexNamed('planejamento_anuais', 'planejamento_anuais_igreja_id_ano_unique')) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->dropUnique(['igreja_id', 'ano']);
            });
        }

        if (! $this->hasIndexNamed('planejamento_anuais', 'planejamento_anuais_ano_unique')) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->unique(['ano']);
            });
        }

        if ($hadForeign && ! $this->hasForeignOnColumns('planejamento_anuais', ['igreja_id'])) {
            Schema::table('planejamento_anuais', function (Blueprint $table) {
                $table->foreign('igreja_id')
                    ->references('id')
                    ->on('igrejas')
                    ->cascadeOnDelete();
            });
        }
    }

    private function hasIndexNamed(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $columns
     */
    private function hasForeignOnColumns(string $table, array $columns): bool
    {
        foreach (Schema::getForeignKeys($table) as $foreign) {
            $fkColumns = $foreign['columns'] ?? [];
            sort($fkColumns);
            $expected = $columns;
            sort($expected);
            if ($fkColumns === $expected) {
                return true;
            }
        }

        return false;
    }

    private function mergeAnuaisPorAno(): void
    {
        $anos = DB::table('planejamento_anuais')->distinct()->orderBy('ano')->pluck('ano');
        $ancoraId = $this->resolveAncoraId();

        foreach ($anos as $ano) {
            $anuais = DB::table('planejamento_anuais')
                ->where('ano', $ano)
                ->orderBy('created_at')
                ->get();

            if ($anuais->count() <= 1) {
                continue;
            }

            $survivor = $ancoraId !== null
                ? ($anuais->firstWhere('igreja_id', $ancoraId) ?? $anuais->first())
                : $anuais->first();

            foreach ($anuais as $anual) {
                if ($anual->id === $survivor->id) {
                    continue;
                }

                DB::table('planejamento_eventos')
                    ->where('planejamento_anual_id', $anual->id)
                    ->update(['planejamento_anual_id' => $survivor->id]);

                $this->mergePastoralTokens($survivor->id, $anual->id);
                $this->mergeAnualToken($survivor->id, $anual->id);

                DB::table('planejamento_anuais')->where('id', $anual->id)->delete();
            }
        }
    }

    private function mergePastoralTokens(string $survivorId, string $loserId): void
    {
        if (! Schema::hasTable('planejamento_pastoral_tokens')) {
            return;
        }

        $loserTokens = DB::table('planejamento_pastoral_tokens')
            ->where('planejamento_anual_id', $loserId)
            ->get();

        foreach ($loserTokens as $token) {
            $exists = DB::table('planejamento_pastoral_tokens')
                ->where('planejamento_anual_id', $survivorId)
                ->where('pastoral_id', $token->pastoral_id)
                ->exists();

            if ($exists) {
                DB::table('planejamento_pastoral_tokens')->where('id', $token->id)->delete();
            } else {
                DB::table('planejamento_pastoral_tokens')
                    ->where('id', $token->id)
                    ->update(['planejamento_anual_id' => $survivorId]);
            }
        }
    }

    private function mergeAnualToken(string $survivorId, string $loserId): void
    {
        if (! Schema::hasTable('planejamento_anual_tokens')) {
            return;
        }

        $survivorHas = DB::table('planejamento_anual_tokens')
            ->where('planejamento_anual_id', $survivorId)
            ->exists();

        if ($survivorHas) {
            DB::table('planejamento_anual_tokens')
                ->where('planejamento_anual_id', $loserId)
                ->delete();
        } else {
            DB::table('planejamento_anual_tokens')
                ->where('planejamento_anual_id', $loserId)
                ->update(['planejamento_anual_id' => $survivorId]);
        }
    }

    private function resolveAncoraId(): ?string
    {
        if (! Schema::hasTable('igrejas')) {
            return null;
        }

        $paroquia = DB::table('igrejas')
            ->where('tipo', 'paroquia')
            ->orderBy('created_at')
            ->value('id');

        if (is_string($paroquia) && $paroquia !== '') {
            return $paroquia;
        }

        $any = DB::table('igrejas')->orderBy('created_at')->value('id');

        return is_string($any) && $any !== '' ? $any : null;
    }
};
