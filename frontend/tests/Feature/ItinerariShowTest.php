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
