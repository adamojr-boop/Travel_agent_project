<?php

namespace Tests\Feature;

use App\Livewire\ItinerariShow;
use App\Livewire\ItinerariIndex;
use App\Models\Fornitore;
use App\Models\Itinerario;
use App\Models\Regione;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ItinerariShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_azioni_del_dettaglio_restano_disponibili(): void
    {
        $user = User::factory()->create();
        $itinerario = Itinerario::create([
            'titolo' => 'Viaggio di prova',
            'type' => 'trip',
            'stato' => 'bozza',
            'user_id' => $user->id,
        ]);
        $this->actingAs($user);

        $this->get(route('itinerari.show', $itinerario->id))
            ->assertOk()
            ->assertSee(route('itinerari.pdf', $itinerario->id))
            ->assertSee(route('itinerari.edit', $itinerario->id))
            ->assertSee('Azioni itinerario')
            ->assertSee('Torna alla lista')
            ->assertSee('Sei sicura di voler eliminare questo itinerario?');

        Livewire::test(ItinerariShow::class, ['id' => $itinerario->id])
            ->assertSee('Segna come confermato')
            ->call('toggleStato')
            ->assertSee('Riporta a bozza')
            ->call('deleteItinerario')
            ->assertRedirect(route('itinerari.index'));

        $this->assertDatabaseMissing('itinerari', ['id' => $itinerario->id]);
    }

    public function test_documento_non_promette_inclusioni_generiche_ma_mostra_quelle_del_servizio(): void
    {
        $user = User::factory()->create();
        $itinerario = Itinerario::create([
            'titolo' => 'Viaggio di prova', 'type' => 'trip', 'stato' => 'bozza', 'user_id' => $user->id,
        ]);
        $giorno = $itinerario->giorni()->create(['numero' => 1]);
        $giorno->servizi()->create([
            'tipo' => 'Private Guide Service', 'titolo' => 'Visita guidata',
            'ordine' => 1, 'inclusioni' => ['Biglietto incluso'],
        ]);
        $this->actingAs($user);
        $this->get(route('itinerari.show', $itinerario->id))
            ->assertOk()
            ->assertSee('Biglietto incluso')
            ->assertDontSee('Daily breakfast in all hotel Accommodations.')
            ->assertDontSee('Complimentary Wi-Fi.');
        $pdf = $this->get(route('itinerari.pdf', $itinerario->id));
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
    }

    public function test_documento_distingue_bozza_e_confermato_e_chiarisce_le_notti(): void
    {
        $user = User::factory()->create();
        $itinerario = Itinerario::create([
            'titolo' => 'Roma', 'type' => 'trip', 'stato' => 'bozza', 'user_id' => $user->id,
            'data_inizio' => '2027-04-15', 'data_fine' => '2027-04-17',
            'notti' => 0, 'durata_giorni' => 1,
        ]);
        $this->actingAs($user);
        $this->get(route('itinerari.show', $itinerario->id))->assertOk()
            ->assertSee('Draft itinerary')
            ->assertSee('Trip nights / days')
            ->assertSee('2 / 3')
            ->assertSee('not hotel nights');
        $itinerario->update(['stato' => 'confermato']);
        $this->get(route('itinerari.show', $itinerario->id))->assertOk()
            ->assertSee('Itinerary marked as confirmed')
            ->assertSee('check individual reservations')
            ->assertDontSee('Draft itinerary');
        $this->get(route('itinerari.pdf', $itinerario->id))->assertOk();
    }

    public function test_documento_non_indovina_la_durata_se_mancano_le_date(): void
    {
        $user = User::factory()->create();
        $itinerario = Itinerario::create([
            'titolo' => 'Roma', 'type' => 'trip', 'stato' => 'bozza', 'user_id' => $user->id,
            'notti' => 2, 'durata_giorni' => 3, 'data_inizio' => '2027-04-15',
        ]);
        $this->actingAs($user)->get(route('itinerari.show', $itinerario->id))
            ->assertOk()
            ->assertSee('— / —')
            ->assertDontSee('not hotel nights');
    }

    public function test_documento_non_aggiunge_note_promesse_o_descrizioni_fornitore(): void
    {
        $user = User::factory()->create();
        $fornitore = Fornitore::create([
            'nome' => 'Hotel Roma', 'ambito' => 'Alloggi', 'user_id' => $user->id,
            'descrizione' => 'Servizio non concordato',
        ]);
        $itinerario = Itinerario::create([
            'titolo' => 'Viaggio di prova', 'type' => 'trip', 'stato' => 'bozza', 'user_id' => $user->id,
        ]);
        $giorno = $itinerario->giorni()->create(['numero' => 1]);
        $giorno->servizi()->create([
            'tipo' => 'Accommodation', 'titolo' => 'Hotel Roma', 'ordine' => 1, 'fornitore_id' => $fornitore->id,
        ]);
        $giorno->servizi()->create([
            'tipo' => 'Meal', 'titolo' => 'Pranzo', 'ordine' => 2, 'descrizione' => 'Descrizione concordata',
        ]);
        $this->actingAs($user)->get(route('itinerari.show', $itinerario->id))
            ->assertOk()
            ->assertSee('Descrizione concordata')
            ->assertDontSee('Servizio non concordato')
            ->assertDontSee('Important notes')
            ->assertDontSee('dedicated Support team')
            ->assertDontSee('Your private transfer can accommodate');
    }

    public function test_lista_paginata_filtri_e_cancellazione_rispettano_l_utente(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $regione = Regione::create(['nome' => 'Lazio']);
        $fornitore = Fornitore::create(['nome' => 'Partner Roma', 'ambito' => 'Alloggi', 'user_id' => $user->id]);
        for ($i = 1; $i <= 13; $i++) {
            $itinerario = Itinerario::create([
                'titolo' => sprintf('Itinerario %02d', $i),
                'type' => $i === 1 ? 'wedding' : 'trip',
                'stato' => 'bozza',
                'user_id' => $user->id,
            ]);
            if ($i === 1) {
                $primo = $itinerario;
                $primo->regioni()->attach($regione);
                $primo->fornitori()->attach($fornitore);
            }
        }
        Itinerario::create([
            'titolo' => 'Itinerario privato',
            'type' => 'trip',
            'stato' => 'bozza',
            'user_id' => User::factory()->create()->id,
        ]);

        Livewire::test(ItinerariIndex::class)
            ->assertSee('Pagina 1 di 2')
            ->assertSee('Itinerario 13')
            ->assertSee('Itinerario 02')
            ->assertDontSee('Itinerario 01')
            ->assertDontSee('Itinerario privato')
            ->call('nextPage')
            ->assertSee('Pagina 2 di 2')
            ->assertSee('Itinerario 01')
            ->assertDontSee('Itinerario 13')
            ->set('selectedType', 'wedding')
            ->assertSet('paginators.page', 1)
            ->assertSee('Itinerario 01')
            ->set('selectedType', 'all')
            ->call('nextPage')
            ->set('regione', (string) $regione->id)
            ->assertSet('paginators.page', 1)
            ->assertSee('Itinerario 01')
            ->set('regione', '')
            ->call('nextPage')
            ->set('fornitore', (string) $fornitore->id)
            ->assertSet('paginators.page', 1)
            ->assertSee('Itinerario 01')
            ->set('fornitore', '')
            ->call('nextPage')
            ->call('setType', 'wedding')
            ->assertSet('paginators.page', 1)
            ->assertSee('Itinerario 01')
            ->call('setType', 'all')
            ->call('nextPage')
            ->call('deleteItinerario', $primo->id)
            ->assertSet('paginators.page', 1)
            ->assertSee('Itinerario 13')
            ->assertDontSee('Nessun itinerario trovato');

        $this->assertDatabaseMissing('itinerari', ['id' => $primo->id]);
    }
}
