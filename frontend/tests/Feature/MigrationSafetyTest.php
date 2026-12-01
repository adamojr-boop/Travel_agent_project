<?php

namespace Tests\Feature;

use App\Livewire\ItinerariEdit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class MigrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function schemaMigration(): object
    {
        return require database_path('migrations/2026_11_05_150000_add_days_and_services_to_itinerari.php');
    }

    private function conversionMigration(): object
    {
        return require database_path('migrations/2026_11_27_120000_convert_legacy_itinerario_voci.php');
    }

    public function test_upgrade_conserva_i_dati_e_converte_le_voci_senza_inventare_la_data(): void
    {
        $schema = $this->schemaMigration();
        $schema->down();

        $trip = DB::table('itinerari')->insertGetId(['titolo' => 'Viaggio precedente', 'prezzo' => 250, 'durata_giorni' => 3]);
        $supplier = DB::table('fornitori')->insertGetId(['nome' => 'Hotel precedente', 'ambito' => 'Alloggi']);
        $link = DB::table('itinerario_fornitore')->insertGetId(['itinerario_id' => $trip, 'fornitore_id' => $supplier]);
        $entry = DB::table('itinerario_voci')->insertGetId([
            'itinerario_id' => $trip, 'fornitore_id' => $supplier, 'descrizione' => 'Hotel Roma',
            'prezzo_a_persona' => 100.25, 'quantita_persone' => 2, 'subtotal' => 210.50,
        ]);

        $schema->up();
        $this->assertDatabaseHas('itinerari', ['id' => $trip, 'titolo' => 'Viaggio precedente', 'durata_giorni' => 3]);
        $this->assertDatabaseHas('fornitori', ['id' => $supplier, 'nome' => 'Hotel precedente']);
        $this->assertDatabaseHas('itinerario_fornitore', ['id' => $link, 'itinerario_id' => $trip, 'fornitore_id' => $supplier]);

        $this->conversionMigration()->up();

        $this->assertDatabaseHas('itinerario_voci', ['id' => $entry, 'subtotal' => 210.50]);
        $day = DB::table('itinerario_giorni')->where('itinerario_id', $trip)->first();
        $this->assertSame(1, $day->numero);
        $this->assertNull($day->data);
        $this->assertDatabaseHas('itinerario_servizi', [
            'giorno_id' => $day->id, 'fornitore_id' => $supplier, 'tipo' => 'Da classificare',
            'titolo' => 'Hotel Roma', 'partecipanti' => 2, 'prezzo_a_persona' => 100.25, 'valuta' => null,
        ]);
    }

    public function test_conversione_esistente_mostra_la_data_e_rimane_modificabile(): void
    {
        $user = User::factory()->create();
        $trip = DB::table('itinerari')->insertGetId([
            'titolo' => 'Viaggio precedente', 'user_id' => $user->id, 'data_inizio' => '2026-06-15',
        ]);
        DB::table('itinerario_voci')->insert([
            'itinerario_id' => $trip, 'descrizione' => 'Visita', 'prezzo_a_persona' => 12.50,
            'quantita_persone' => 2, 'subtotal' => 25,
        ]);
        $this->conversionMigration()->up();
        $this->actingAs($user);

        $this->get(route('itinerari.show', $trip))->assertOk()
            ->assertSee('15/06/2026 (giorno 1)')
            ->assertSee('Da classificare')
            ->assertSee('12.50 (valuta da definire)');

        Livewire::test(ItinerariEdit::class, ['id' => $trip])
            ->assertSee('Da classificare')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertDatabaseHas('itinerario_voci', ['itinerario_id' => $trip, 'subtotal' => 25]);
        $this->assertDatabaseHas('itinerario_servizi', ['tipo' => 'Da classificare', 'titolo' => 'Visita', 'prezzo_a_persona' => 12.50]);
    }

    public function test_conversione_si_ferma_senza_modifiche_se_esistono_giorni(): void
    {
        $first = DB::table('itinerari')->insertGetId(['titolo' => 'Primo']);
        $second = DB::table('itinerari')->insertGetId(['titolo' => 'Secondo']);
        foreach ([$first, $second] as $trip) {
            DB::table('itinerario_voci')->insert(['itinerario_id' => $trip, 'descrizione' => 'Voce']);
        }
        DB::table('itinerario_giorni')->insert(['itinerario_id' => $second, 'numero' => 1]);

        try {
            $this->conversionMigration()->up();
            $this->fail('La conversione avrebbe dovuto fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('contiene già giorni', $exception->getMessage());
        }

        $this->assertDatabaseCount('itinerario_voci', 2);
        $this->assertDatabaseCount('itinerario_giorni', 1);
        $this->assertDatabaseCount('itinerario_servizi', 0);
    }

    public function test_conversione_rifiuta_fornitori_di_un_altro_utente(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $trip = DB::table('itinerari')->insertGetId(['titolo' => 'Viaggio', 'user_id' => $owner->id]);
        $supplier = DB::table('fornitori')->insertGetId(['nome' => 'Hotel', 'ambito' => 'Alloggi', 'user_id' => $other->id]);
        DB::table('itinerario_voci')->insert([
            'itinerario_id' => $trip, 'fornitore_id' => $supplier, 'descrizione' => 'Hotel',
        ]);

        try {
            $this->conversionMigration()->up();
            $this->fail('La conversione avrebbe dovuto fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('verificare la voce', $exception->getMessage());
        }
        $this->assertDatabaseCount('itinerario_voci', 1);
        $this->assertDatabaseCount('itinerario_giorni', 0);
        $this->assertDatabaseCount('itinerario_servizi', 0);
    }

    public function test_conversione_blocca_valori_non_supportati_senza_perdere_le_voci(): void
    {
        $trip = DB::table('itinerari')->insertGetId(['titolo' => 'Viaggio']);
        $entry = DB::table('itinerario_voci')->insertGetId([
            'itinerario_id' => $trip, 'descrizione' => 'Voce', 'quantita_persone' => 65536,
        ]);
        foreach ([
            ['quantita_persone' => 65536, 'prezzo_a_persona' => 0],
            ['quantita_persone' => 1, 'prezzo_a_persona' => -5],
        ] as $invalid) {
            DB::table('itinerario_voci')->where('id', $entry)->update($invalid);
            try {
                $this->conversionMigration()->up();
                $this->fail('La conversione avrebbe dovuto fermarsi.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('verificare la voce', $exception->getMessage());
            }
            $this->assertDatabaseHas('itinerario_voci', ['id' => $entry] + $invalid);
            $this->assertDatabaseCount('itinerario_giorni', 0);
        }
    }

    public function test_rollback_bloccato_se_eliminerebbe_dati(): void
    {
        $trip = DB::table('itinerari')->insertGetId(['titolo' => 'Viaggio', 'data_inizio' => '2026-06-15']);
        try {
            $this->schemaMigration()->down();
            $this->fail('Il rollback avrebbe dovuto fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback bloccato', $exception->getMessage());
        }
        $this->assertDatabaseHas('itinerari', ['id' => $trip, 'data_inizio' => '2026-06-15']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback della conversione bloccato');
        $this->conversionMigration()->down();
    }

    public function test_migrazione_mantiene_lo_stato_dei_dati_iniziali_anche_dopo_la_cancellazione(): void
    {
        $migration = require database_path('migrations/2026_11_27_130000_preserve_initial_data_claim.php');
        $migration->down();
        $user = User::factory()->create();
        DB::table('initial_data_owner')->where('id', 1)->update(['user_id' => $user->id]);

        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('initial_data_owner', ['id' => 1, 'user_id' => $user->id, 'claimed' => true]);
        DB::table('initial_data_owner')->where('id', 1)->update(['user_id' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback bloccato');
        $migration->down();
    }

    public function test_migrazione_tappe_conserva_le_chat_e_blocca_il_rollback_con_dati(): void
    {
        $migration = require database_path('migrations/2026_11_30_220000_add_chat_stop_confirmation.php');
        $migration->down();
        $user = User::factory()->create();
        $id = DB::table('conversations')->insertGetId(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('conversations', ['id' => $id, 'titolo' => 'Chat precedente']);
        foreach (['confirmed_stops', 'stop_proposal'] as $column) {
            $data = json_encode(['Roma']);
            DB::table('conversations')->where('id', $id)->update([$column => $data]);
            try {
                $migration->down();
                $this->fail('Il rollback avrebbe dovuto fermarsi.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Rollback bloccato', $exception->getMessage());
            }
            $this->assertSame($data, DB::table('conversations')->where('id', $id)->value($column));
            DB::table('conversations')->where('id', $id)->update([$column => null]);
        }
    }

    public function test_migrazione_punto_di_ritorno_conserva_le_chat_e_blocca_il_rollback_con_dati(): void
    {
        $migration = require database_path('migrations/2026_12_01_140000_add_return_stop_index.php');
        $migration->down();
        $user = User::factory()->create();
        $id = DB::table('conversations')->insertGetId(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('conversations', ['id' => $id, 'titolo' => 'Chat precedente', 'return_stop_index' => null]);
        DB::table('conversations')->where('id', $id)->update(['return_stop_index' => 1]);
        try {
            $migration->down();
            $this->fail('Il rollback avrebbe dovuto fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback bloccato', $exception->getMessage());
        }
        $this->assertEquals(1, DB::table('conversations')->where('id', $id)->value('return_stop_index'));
    }

    public function test_migrazione_modalita_preserva_chat_e_blocca_rollback_con_scelte(): void
    {
        $migration = require database_path('migrations/2026_12_01_143000_add_chat_mode.php');
        $migration->down();
        $user = User::factory()->create();
        $id = DB::table('conversations')->insertGetId(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('conversations', ['id' => $id, 'titolo' => 'Chat precedente', 'chat_mode' => 'privato']);
        DB::table('conversations')->where('id', $id)->update(['chat_mode' => 'professionale']);
        try {
            $migration->down();
            $this->fail('Il rollback avrebbe dovuto fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback bloccato', $exception->getMessage());
        }
        $this->assertSame('professionale', DB::table('conversations')->where('id', $id)->value('chat_mode'));
    }

    public function test_migrazione_proposte_preserva_chat_e_blocca_rollback_con_dati(): void
    {
        $migration = require database_path('migrations/2026_12_01_151500_add_professional_proposal.php');
        $migration->down();
        $user = User::factory()->create();
        $id = DB::table('conversations')->insertGetId(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        $migration->up();
        $migration->up();
        $this->assertDatabaseHas('conversations', ['id' => $id, 'titolo' => 'Chat precedente', 'professional_proposal' => null]);
        $proposal = json_encode(['titolo' => 'Roma']);
        DB::table('conversations')->where('id', $id)->update(['professional_proposal' => $proposal]);
        try {
            $migration->down();
            $this->fail('Il rollback avrebbe dovuto fermarsi.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Rollback bloccato', $exception->getMessage());
        }
        $this->assertSame($proposal, DB::table('conversations')->where('id', $id)->value('professional_proposal'));
    }

    public function test_migrazione_revisione_preserva_chat_e_blocca_rollback_con_dati(): void
    {
        $migration = require database_path('migrations/2026_12_01_160000_add_review_progress.php');
        $migration->down();
        $user = User::factory()->create();
        $id = DB::table('conversations')->insertGetId(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        $migration->up();
        $this->assertDatabaseHas('conversations', ['id' => $id, 'titolo' => 'Chat precedente', 'review_progress' => null]);
        $progress = json_encode(['titolo' => 'Modifica']);
        DB::table('conversations')->where('id', $id)->update(['review_progress' => $progress]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rollback bloccato');
        $migration->down();
    }
}
