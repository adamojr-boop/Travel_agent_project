<?php

namespace Tests\Feature;

use App\Livewire\Chatbot;
use App\Livewire\ChatHistory;
use App\Livewire\ItinerariEdit;
use App\Models\Conversation;
use App\Models\Itinerario;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Tests\TestCase;

class ChatHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function propostaProfessionale(): array
    {
        return [
            'titolo' => 'Roma', 'type' => 'trip', 'data_inizio' => '2027-04-15',
            'data_fine' => '2027-04-17', 'persone' => 20, 'valuta' => 'EUR',
            'giorni' => [[
                'numero' => 1, 'data' => '2027-04-15', 'citta' => 'Rome',
                'servizi' => [
                    ['tipo' => 'Train Journey', 'titolo' => 'Train'],
                    ['tipo' => 'Accommodation', 'titolo' => 'Hotel non richiesto'],
                    ['tipo' => 'Meal', 'titolo' => 'Pranzo'],
                ],
            ]],
        ];
    }

    public function test_proposta_richiede_revisione_e_salva_solo_la_versione_modificata(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $conversation->chat_mode = 'professionale';
        $conversation->save();
        $proposal = $this->propostaProfessionale();
        Http::fake(['*' => Http::response(
            json_encode(['type' => 'professional_proposal', 'proposal' => $proposal])."\n"
            ."{\"type\":\"replace\",\"content\":\"Rivedi la proposta\"}\n{\"type\":\"done\"}\n"
        )]);

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Prepara proposta')
            ->call('ask')->call('generateResponse')
            ->assertSet('hasProfessionalProposal', true)
            ->assertSee("Rivedi e conferma l'itinerario", false)
            ->assertSee(route('chat.proposal.review', $conversation->id));
        $html = $chat->html();
        $start = strpos($html, 'class="chat-box"');
        $end = strpos($html, '<form id="submitForm"');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $this->assertStringContainsString("Rivedi e conferma l'itinerario", substr($html, $start, $end - $start));
        $this->assertDatabaseCount('itinerari', 0);
        $this->assertSame('Hotel non richiesto', $conversation->fresh()->professional_proposal['giorni'][0]['servizi'][1]['titolo']);
        $this->get(route('chat.proposal.review', $conversation->id))->assertOk()->assertSee('Rivedi la proposta');

        $review = Livewire::test(ItinerariEdit::class, ['conversationId' => $conversation->id])
            ->assertSet('giorni.0.servizi.1.titolo', 'Hotel non richiesto')
            ->call('rimuoviServizio', 0, 1)
            ->set('giorni.0.intro', 'Benvenuto scritto manualmente')
            ->set('giorni.0.servizi.1.descrizione', 'Descrizione scritta manualmente')
            ->call('save')->assertHasNoErrors();
        $itinerario = Itinerario::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('bozza', $itinerario->stato);
        $this->assertSame(['Train', 'Pranzo'], $itinerario->giorni->first()->servizi->pluck('titolo')->all());
        $this->assertNull($conversation->fresh()->professional_proposal);
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->assertDontSee("Rivedi e conferma l'itinerario", false);
        $this->get(route('itinerari.show', $itinerario->id))->assertOk()
            ->assertSee('Train')->assertSee('Pranzo')->assertDontSee('Hotel non richiesto')
            ->assertSee('Benvenuto scritto manualmente')->assertSee('Descrizione scritta manualmente');
        $this->get(route('itinerari.pdf', $itinerario->id))->assertOk();
        $review->call('save')->assertHasErrors(['proposal']);
        $this->assertDatabaseCount('itinerari', 1);
    }

    public function test_proposta_interrotta_o_in_modalita_privata_non_viene_salvata(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $event = json_encode(['type' => 'professional_proposal', 'proposal' => $this->propostaProfessionale()])."\n";
        Http::fakeSequence()->push($event."{\"type\":\"done\"}\n")->push($event."{\"type\":\"error\"}\n");
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Proposta')->call('ask')->call('generateResponse')
            ->assertSet('hasProfessionalProposal', false)
            ->call('setChatMode', 'professionale')
            ->set('currentMessage', 'Proposta')->call('ask')->call('generateResponse')
            ->assertSet('hasProfessionalProposal', false);
        $this->assertNull($conversation->fresh()->professional_proposal);
        $this->assertDatabaseCount('itinerari', 0);
    }

    public function test_revisione_non_puo_salvare_proposta_cambiata_o_di_altro_utente(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $owner->id]);
        $conversation->chat_mode = 'professionale';
        $conversation->professional_proposal = $this->propostaProfessionale();
        $conversation->save();
        $this->actingAs($other)->get(route('chat.proposal.review', $conversation->id))->assertNotFound();
        $this->actingAs($owner);
        $review = Livewire::test(ItinerariEdit::class, ['conversationId' => $conversation->id]);
        $conversation->increment('stop_revision');
        $review->call('save')->assertHasErrors(['proposal']);
        $this->assertDatabaseCount('itinerari', 0);
        $this->assertNotNull($conversation->fresh()->professional_proposal);
    }

    public function test_ritorno_alla_chat_conserva_modifiche_incomplete_senza_salvare_bozza(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $conversation->chat_mode = 'professionale';
        $conversation->professional_proposal = $this->propostaProfessionale();
        $conversation->save();
        Livewire::test(ItinerariEdit::class, ['conversationId' => $conversation->id])
            ->call('rimuoviServizio', 0, 1)
            ->set('giorni.0.servizi.0.titolo', '')
            ->call('tornaAllaChat')->assertHasNoErrors()
            ->assertRedirect(route('chat.index', $conversation->id));
        $this->assertDatabaseCount('itinerari', 0);
        $this->assertNotNull($conversation->fresh()->review_progress);
        $this->assertSame('Hotel non richiesto', $conversation->fresh()->professional_proposal['giorni'][0]['servizi'][1]['titolo']);
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->assertSee('Modifiche in revisione conservate')
            ->assertSee('Scarta modifiche');
        Livewire::test(ItinerariEdit::class, ['conversationId' => $conversation->id])
            ->assertSet('giorni.0.servizi.0.titolo', '')
            ->assertCount('giorni.0.servizi', 2)
            ->call('save')->assertHasErrors(['giorni.0.servizi.0.titolo'])
            ->set('giorni.0.servizi.0.titolo', 'Treno corretto')
            ->call('save')->assertHasNoErrors();
        $itinerario = Itinerario::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(['Treno corretto', 'Pranzo'], $itinerario->giorni->first()->servizi->pluck('titolo')->all());
        $this->assertNull($conversation->fresh()->review_progress);
    }

    public function test_revisione_in_corso_blocca_proposte_ai_e_puo_essere_scartata(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $conversation->chat_mode = 'professionale';
        $conversation->professional_proposal = $this->propostaProfessionale();
        $conversation->save();
        Livewire::test(ItinerariEdit::class, ['conversationId' => $conversation->id])
            ->set('titolo', 'Modifica incompleta')->call('tornaAllaChat')->assertHasNoErrors();
        $oldProgress = $conversation->fresh()->review_progress;
        $event = json_encode(['type' => 'professional_proposal', 'proposal' => $this->propostaProfessionale()])."\n";
        Http::fake(['*' => Http::response($event."{\"type\":\"done\"}\n")]);
        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Cambia programma')->call('ask')->call('generateResponse')
            ->assertSet('hasReviewProgress', true);
        Http::assertSent(fn ($request) => $request['review_in_progress'] === true);
        $this->assertSame($oldProgress, $conversation->fresh()->review_progress);
        $chat->call('discardReviewProgress')->assertSet('hasReviewProgress', false);
        $this->assertNull($conversation->fresh()->review_progress);
        $this->assertNotNull($conversation->fresh()->professional_proposal);
    }

    public function test_ritorno_senza_modifiche_non_blocca_il_bot(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $conversation->chat_mode = 'professionale';
        $conversation->professional_proposal = $this->propostaProfessionale();
        $conversation->save();
        Livewire::test(ItinerariEdit::class, ['conversationId' => $conversation->id])
            ->call('tornaAllaChat')->assertHasNoErrors();
        $this->assertNull($conversation->fresh()->review_progress);
    }

    public function test_proposta_e_inviata_solo_in_modalita_professionale_e_svuotata_con_la_chat(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $conversation->chat_mode = 'professionale';
        $conversation->professional_proposal = $this->propostaProfessionale();
        $conversation->save();
        Http::fake(['*' => Http::response("{\"type\":\"done\"}\n")]);
        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->assertSee("Rivedi e conferma l'itinerario", false)
            ->set('currentMessage', 'Modifica')->call('ask')->call('generateResponse')
            ->call('setChatMode', 'privato')
            ->assertDontSee("Rivedi e conferma l'itinerario", false)
            ->set('currentMessage', 'Ciao')->call('ask')->call('generateResponse');
        Http::assertSent(fn ($request) => $request['mode'] === 'professionale'
            && $request['professional_proposal']['titolo'] === 'Roma');
        Http::assertSent(fn ($request) => $request['mode'] === 'privato'
            && $request['professional_proposal'] === null);
        $chat->call('clearCurrentChat');
        $this->assertNull($conversation->fresh()->professional_proposal);
    }

    public function test_avviso_limite_sostituisce_il_suggerimento_e_scompare_quando_corretto(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Chatbot::class)
            ->assertSee('Massimo 4.000 caratteri per messaggio.')
            ->set('currentMessage', str_repeat('é', 4001))
            ->assertSee('Il messaggio non può superare i 4.000 caratteri.')
            ->assertDontSee('Massimo 4.000 caratteri per messaggio.')
            ->assertSee('aria-invalid="true"', false)
            ->set('currentMessage', str_repeat('é', 4000))
            ->assertDontSee('Il messaggio non può superare i 4.000 caratteri.')
            ->assertSee('Massimo 4.000 caratteri per messaggio.')
            ->assertSee('aria-invalid="false"', false);
    }

    public function test_messaggi_oltre_il_limite_non_vengono_salvati_o_inviati(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake();
        $message = str_repeat('é', 4001);

        Livewire::test(Chatbot::class)
            ->set('currentMessage', $message)
            ->call('ask')
            ->assertHasErrors(['currentMessage' => 'max'])
            ->assertSee('Il messaggio non può superare i 4.000 caratteri.')
            ->assertSet('currentMessage', $message);

        $this->assertDatabaseCount('messages', 0);
        Http::assertNothingSent();
    }

    public function test_messaggio_al_limite_e_cronologia_precedente_rimangono_utilizzabili(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        $oldMessage = str_repeat('a', 4001);
        Message::create(['conversation_id' => $conversation->id, 'role' => 'human', 'content' => $oldMessage]);
        $message = str_repeat('é', 4000);
        Http::fake(['*' => Http::response("{\"type\":\"done\"}\n")]);

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', $message)
            ->call('ask')
            ->assertHasNoErrors()
            ->call('generateResponse')
            ->assertSet('responseError', '');

        $this->assertDatabaseHas('messages', ['role' => 'human', 'content' => $message]);
        $this->assertDatabaseHas('messages', ['role' => 'human', 'content' => $oldMessage]);
        Http::assertSent(fn ($request) => $request['messages'][0]['content'] === $oldMessage
            && $request['messages'][1]['content'] === $message);
    }

    public function test_la_cronologia_non_puo_essere_manomessa_dal_client(): void
    {
        $this->actingAs(User::factory()->create());
        $this->expectException(CannotUpdateLockedPropertyException::class);

        Livewire::test(Chatbot::class)->set('chatMessages', [
            ['type' => 'human', 'content' => str_repeat('a', 4001)],
        ]);
    }

    public function test_un_messaggio_in_cronologia_non_puo_essere_manomesso_dal_client(): void
    {
        $this->actingAs(User::factory()->create());
        $chat = Livewire::test(Chatbot::class)->set('currentMessage', 'Salve')->call('ask');
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $chat->set('chatMessages.0.content', str_repeat('a', 4001));
    }

    public function test_limite_chat_per_utente_blocca_la_richiesta_e_scade_dopo_un_minuto(): void
    {
        $this->freezeTime();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->actingAs($first);
        Http::fake(fn () => Http::response("{\"type\":\"chunk\",\"content\":\"OK\"}\n{\"type\":\"done\"}\n"));

        $chat = Livewire::test(Chatbot::class);
        for ($i = 1; $i <= 10; $i++) {
            $chat->set('currentMessage', "Messaggio {$i}")->call('ask')->call('generateResponse')
                ->assertSet('responseError', '');
        }
        Http::assertSentCount(10);

        $this->travel(30)->seconds();
        $chat->set('currentMessage', 'Messaggio in attesa')
            ->call('ask')
            ->assertSet('currentMessage', 'Messaggio in attesa')
            ->assertSee('Riprova tra 30 secondi');
        $this->assertDatabaseMissing('messages', ['role' => 'human', 'content' => 'Messaggio in attesa']);

        $chat->call('generateResponse')->assertSee('Riprova tra 30 secondi');
        Http::assertSentCount(10);

        $this->actingAs($second);
        Livewire::test(Chatbot::class)->set('currentMessage', 'Altro account')
            ->call('ask')->call('generateResponse')->assertSet('responseError', '');
        Http::assertSentCount(11);

        $this->actingAs($first);
        $this->travel(30)->seconds();
        $chat->call('ask')->call('generateResponse')->assertSet('responseError', '');
        Http::assertSentCount(12);
        $this->assertSame(1, Message::where('role', 'human')->where('content', 'Messaggio in attesa')->count());
    }

    public function test_risposta_streaming_completa_viene_salvata(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake(['*' => Http::response(
            "{\"type\":\"chunk\",\"content\":\"Ciao \"}\n{\"type\":\"chunk\",\"content\":\"viaggiatore\"}\n{\"type\":\"done\"}\n"
        )]);

        Livewire::test(Chatbot::class)
            ->set('currentMessage', 'Salve')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Ciao viaggiatore')
            ->assertSet('responseError', '');

        $this->assertDatabaseHas('messages', ['role' => 'ai', 'content' => 'Ciao viaggiatore']);
    }

    public function test_la_scheda_sostituisce_il_testo_precedente_nella_risposta_salvata(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fake(['*' => Http::response(
            "{\"type\":\"chunk\",\"content\":\"Percorso errato\"}\n"
            ."{\"type\":\"replace\",\"content\":\"Tappe verificate: Da Clara\"}\n"
            ."{\"type\":\"done\"}\n"
        )]);

        Livewire::test(Chatbot::class)
            ->set('currentMessage', 'Percorso')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Tappe verificate: Da Clara')
            ->assertDontSee('Percorso errato')
            ->assertSet('responseError', '');

        $this->assertDatabaseHas('messages', ['role' => 'ai', 'content' => 'Tappe verificate: Da Clara']);
        $this->assertDatabaseMissing('messages', ['role' => 'ai', 'content' => 'Percorso errato']);
    }

    public function test_le_modifiche_in_chat_aggiornano_le_tappe_e_vengono_inviate_al_bot(): void
    {
        $this->actingAs(User::factory()->create());
        Http::fakeSequence()
            ->push(json_encode(['type' => 'stops_update', 'tappe' => ['Roma', 'Ristorante A']])."\n"
                ."{\"type\":\"replace\",\"content\":\"Tappe aggiornate.\"}\n{\"type\":\"done\"}\n")
            ->push(json_encode(['type' => 'stops_update', 'tappe' => ['Roma']])."\n"
                ."{\"type\":\"replace\",\"content\":\"Tappe aggiornate.\"}\n{\"type\":\"done\"}\n");
        $chat = Livewire::test(Chatbot::class)
            ->set('currentMessage', 'Aggiungi Roma e il ristorante A')
            ->call('ask')->call('generateResponse')
            ->assertSet('confirmedStops', ['Roma', 'Ristorante A'])
            ->assertDontSee('Conferma tappe')
            ->set('currentMessage', 'Rimuovi il ristorante A')
            ->call('ask')->call('generateResponse')
            ->assertSet('confirmedStops', ['Roma']);
        Http::assertSent(fn ($request) => $request['confirmed_stops'] === ['Roma', 'Ristorante A']);
        $conversation = Conversation::findOrFail($chat->get('conversationId'));
        $this->assertSame(['Roma'], $conversation->confirmed_stops);
        $this->assertNull($conversation->stop_proposal);
    }

    public function test_modalita_professionale_persistente_non_invia_tappe_private(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Casa', 'Rocca', 'Casa'];
        $conversation->return_stop_index = 1;
        $conversation->save();
        Http::fake(['*' => Http::response("{\"type\":\"chunk\",\"content\":\"Proposta gruppo\"}\n{\"type\":\"done\"}\n")]);

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->assertSet('chatMode', 'privato')
            ->call('setChatMode', 'professionale')
            ->assertSet('chatMode', 'professionale')
            ->assertDontSee('Tappe salvate')
            ->set('currentMessage', 'Organizza il viaggio per un gruppo')
            ->call('ask')->call('generateResponse')
            ->assertSee('Proposta gruppo');
        Http::assertSent(fn ($request) => $request['mode'] === 'professionale'
            && $request['confirmed_stops'] === [] && $request['return_stop_index'] === null);
        $this->assertSame('professionale', $conversation->fresh()->chat_mode);
        $this->assertSame(['Casa', 'Rocca', 'Casa'], $conversation->fresh()->confirmed_stops);
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->assertSet('chatMode', 'professionale')
            ->call('setChatMode', 'privato')
            ->assertSet('chatMode', 'privato')
            ->assertDontSee('Tappe salvate');
    }

    public function test_modalita_non_valida_o_manomessa_non_viene_accettata(): void
    {
        $this->actingAs(User::factory()->create());
        $chat = Livewire::test(Chatbot::class)
            ->call('setChatMode', 'altra')
            ->assertHasErrors(['mode']);
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $chat->set('chatMode', 'professionale');
    }

    public function test_modalita_professionale_non_puo_sovrascrivere_le_tappe_private(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Casa', 'Rocca', 'Casa'];
        $conversation->return_stop_index = 1;
        $conversation->chat_mode = 'professionale';
        $conversation->save();
        Http::fake(['*' => Http::response(
            "{\"type\":\"stops_update\",\"tappe\":[\"Roma\",\"Firenze\"],\"indice_ritorno\":null}\n{\"type\":\"done\"}\n"
        )]);
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Prepara itinerario')
            ->call('ask')->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $this->assertSame(['Casa', 'Rocca', 'Casa'], $conversation->fresh()->confirmed_stops);
        $this->assertSame(1, $conversation->fresh()->return_stop_index);
    }

    public function test_cambio_modalita_durante_generazione_non_salva_risposta_obsoleta(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        Http::fake(function () use ($conversation) {
            $conversation->chat_mode = 'professionale';
            $conversation->stop_revision++;
            $conversation->save();
            return Http::response("{\"type\":\"chunk\",\"content\":\"Risposta obsoleta\"}\n{\"type\":\"done\"}\n");
        });
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Organizza')->call('ask')->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $this->assertDatabaseMissing('messages', ['conversation_id' => $conversation->id, 'role' => 'ai']);
    }

    public function test_primo_percorso_calcolato_viene_salvato_e_inviato_alla_richiesta_successiva(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        Http::fakeSequence()
            ->push(json_encode(['type' => 'stops_update', 'tappe' => ['Roma', 'Vieste', 'Roma'], 'indice_ritorno' => 1])."\n"
                ."{\"type\":\"replace\",\"content\":\"Percorso calcolato\"}\n{\"type\":\"done\"}\n")
            ->push("{\"type\":\"replace\",\"content\":\"Risposta\"}\n{\"type\":\"done\"}\n");

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Calcola il percorso')->call('ask')->call('generateResponse')
            ->assertSet('responseError', '');
        $this->assertSame(['Roma', 'Vieste', 'Roma'], $conversation->fresh()->confirmed_stops);
        $this->assertSame(1, $conversation->fresh()->return_stop_index);
        $chat->set('currentMessage', 'Aggiungi Roma Termini')->call('ask')->call('generateResponse')
            ->assertSet('responseError', '');
        Http::assertSent(fn ($request) => $request['confirmed_stops'] === ['Roma', 'Vieste', 'Roma']
            && $request['return_stop_index'] === 1);
    }

    public function test_punto_di_ritorno_scelto_viene_salvato_e_inviato_al_bot(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma', 'Vieste', 'Peschici', 'Roma'];
        $conversation->save();
        $answer = "Punto di ritorno confermato: Vieste.\n\n[Andata](https://www.google.com/maps/dir/?api=1)";
        Http::fakeSequence()
            ->push("{\"type\":\"return_point\",\"indice_ritorno\":1}\n"
                .json_encode(['type' => 'replace', 'content' => $answer])."\n{\"type\":\"done\"}\n")
            ->push("{\"type\":\"replace\",\"content\":\"Percorso\"}\n{\"type\":\"done\"}\n");

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Vieste')->call('ask')->call('generateResponse')
            ->assertSet('responseError', '');
        $this->assertSame(1, $conversation->fresh()->return_stop_index);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id, 'role' => 'ai', 'content' => $answer,
        ]);
        $chat->set('currentMessage', 'Ricalcola il percorso')->call('ask')->call('generateResponse')
            ->assertSet('responseError', '');
        Http::assertSent(fn ($request) => $request['confirmed_stops'] === ['Roma', 'Vieste', 'Peschici', 'Roma']
            && $request['return_stop_index'] === 1);
    }

    public function test_punto_di_ritorno_viene_salvato_inviato_e_aggiornato_con_le_tappe(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Casa', 'Rocca', 'Casa'];
        $conversation->save();
        Http::fakeSequence()
            ->push(json_encode(['type' => 'return_point', 'indice_ritorno' => 1])."\n"
                ."{\"type\":\"replace\",\"content\":\"Percorso\"}\n{\"type\":\"done\"}\n")
            ->push(json_encode(['type' => 'stops_update', 'tappe' => ['Casa', 'Pranzo', 'Rocca', 'Casa'], 'indice_ritorno' => 2])."\n"
                ."{\"type\":\"replace\",\"content\":\"Tappe aggiornate\"}\n{\"type\":\"done\"}\n");

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Il ritorno inizia a Rocca')->call('ask')->call('generateResponse')
            ->assertSet('responseError', '');
        $this->assertSame(1, $conversation->fresh()->return_stop_index);
        $chat->set('currentMessage', 'Aggiungi pranzo')->call('ask')->call('generateResponse')
            ->assertSet('responseError', '');
        Http::assertSent(fn ($request) => $request['return_stop_index'] === 1
            && $request['confirmed_stops'] === ['Casa', 'Rocca', 'Casa']);
        $this->assertSame(2, $conversation->fresh()->return_stop_index);
        $this->assertSame(['Casa', 'Pranzo', 'Rocca', 'Casa'], $conversation->fresh()->confirmed_stops);
        $chat->call('clearCurrentChat');
        $this->assertNull($conversation->fresh()->return_stop_index);
    }

    public function test_punto_di_ritorno_invalido_o_stream_interrotto_non_vengono_salvati(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Casa', 'Rocca', 'Casa'];
        $conversation->return_stop_index = 1;
        $conversation->save();
        Http::fakeSequence()
            ->push("{\"type\":\"return_point\",\"indice_ritorno\":2}\n{\"type\":\"done\"}\n")
            ->push("{\"type\":\"stops_update\",\"tappe\":[\"Casa\",\"Pranzo\",\"Rocca\",\"Casa\"],\"indice_ritorno\":2}\n{\"type\":\"error\"}\n");
        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id]);
        $chat->set('currentMessage', 'Aggiorna')->call('ask')->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $chat->set('currentMessage', 'Riprova')->call('ask')->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $this->assertSame(1, $conversation->fresh()->return_stop_index);
        $this->assertSame(['Casa', 'Rocca', 'Casa'], $conversation->fresh()->confirmed_stops);
    }

    public function test_una_proposta_precedente_non_viene_applicata_automaticamente(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma', 'Ristorante A'];
        $proposal = ['id' => 'test-id', 'base_revision' => 0, 'tappe' => ['Roma', 'Ristorante B']];
        $conversation->stop_proposal = $proposal;
        $conversation->save();
        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->assertSee('Proposta precedente non applicata')
            ->assertSee('Ristorante B')
            ->assertSet('confirmedStops', ['Roma', 'Ristorante A'])
            ->assertDontSee('Conferma tappe');
        $this->assertSame($proposal, $conversation->fresh()->stop_proposal);
    }

    public function test_tappe_e_proposte_non_possono_essere_manomesse_dal_client(): void
    {
        $this->actingAs(User::factory()->create());
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Chatbot::class)->set('confirmedStops', ['Tappa inventata']);
    }

    public function test_rimozione_di_tutte_le_tappe_avviene_in_chat(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma'];
        $conversation->save();
        Http::fake(['*' => Http::response("{\"type\":\"stops_update\",\"tappe\":[]}\n{\"type\":\"done\"}\n")]);

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Togli tutte le tappe')
            ->call('ask')
            ->call('generateResponse')
            ->assertSet('confirmedStops', []);
        $this->assertSame([], $conversation->fresh()->confirmed_stops);
    }

    public function test_aggiornamento_non_valido_non_sostituisce_le_tappe(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $proposal = ['id' => 'test-id', 'base_revision' => 0, 'tappe' => ['Roma']];
        $conversation->stop_proposal = $proposal;
        $conversation->save();
        Http::fake(['*' => Http::response("{\"type\":\"stops_update\",\"tappe\":[\"   \"]}\n{\"type\":\"done\"}\n")]);

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Aggiorna')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $this->assertSame($proposal, $conversation->fresh()->stop_proposal);
    }

    public function test_le_tappe_sono_salvate_se_il_ricalcolo_del_percorso_fallisce(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma'];
        $conversation->save();
        Http::fake(['*' => Http::response(
            json_encode(['type' => 'stops_update', 'tappe' => ['Roma', 'Milano']])."\n"
            .json_encode(['type' => 'replace', 'content' => 'Tappe aggiornate. Non è stato possibile aggiornare il percorso: riprova il calcolo.'])."\n"
            ."{\"type\":\"done\"}\n"
        )]);

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Aggiungi Milano')
            ->call('ask')->call('generateResponse')
            ->assertSet('confirmedStops', ['Roma', 'Milano'])
            ->assertSee('Non è stato possibile aggiornare il percorso');
        $this->assertSame(['Roma', 'Milano'], $conversation->fresh()->confirmed_stops);
    }

    public function test_stream_interrotto_non_salva_le_tappe_annunciate(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma'];
        $conversation->save();
        Http::fake(['*' => Http::response(
            json_encode(['type' => 'stops_update', 'tappe' => ['Roma', 'Milano']])."\n"
            ."{\"type\":\"error\"}\n"
        )]);

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Aggiungi Milano')
            ->call('ask')->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $this->assertSame(['Roma'], $conversation->fresh()->confirmed_stops);
    }

    public function test_svuotare_la_chat_rimuove_tappe_e_proposte(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma'];
        $conversation->stop_proposal = ['id' => 'test-id', 'base_revision' => 0, 'tappe' => ['Milano']];
        $conversation->save();

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->call('clearCurrentChat')
            ->assertSet('confirmedStops', [])
            ->assertSet('stopProposal', null);
        $this->assertNull($conversation->fresh()->confirmed_stops);
        $this->assertNull($conversation->fresh()->stop_proposal);
        $this->assertSame(1, $conversation->fresh()->stop_revision);
    }

    public function test_una_risposta_basata_su_tappe_non_piu_attuali_non_salva_la_modifica(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        Http::fake(function () use ($conversation) {
            $conversation->stop_revision++;
            $conversation->save();
            return Http::response(json_encode(['type' => 'stops_update', 'tappe' => ['Roma']])."\n"
                ."{\"type\":\"done\"}\n");
        });

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Proponi Roma')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta')
            ->assertSet('stopProposal', null);
        $this->assertNull($conversation->fresh()->confirmed_stops);
        $this->assertDatabaseMissing('messages', ['conversation_id' => $conversation->id, 'role' => 'ai']);
    }

    public function test_errori_chat_non_salvano_risposte_incomplete_o_dettagli(): void
    {
        $this->actingAs(User::factory()->create());
        Log::spy();

        $responses = [
            "{\"type\":\"chunk\",\"content\":\"Parziale\"}\n{\"type\":\"error\",\"detail\":\"segreto\"}\n",
            "{\"type\":\"replace\",\"content\":\"Scheda incompleta\"}\n{\"type\":\"error\"}\n",
            "{\"type\":\"chunk\",\"content\":\"Parziale\"}\n",
            "non-json segreto\n",
            ['segreto', 500],
            new ConnectionException('segreto'),
        ];
        Http::fake(function () use (&$responses) {
            $response = array_shift($responses);
            if ($response instanceof ConnectionException) {
                throw $response;
            }
            if (is_array($response)) {
                return Http::response($response[0], $response[1]);
            }
            return Http::response($response);
        });

        for ($i = 0; $i < 6; $i++) {
            Livewire::test(Chatbot::class)
                ->set('currentMessage', 'Salve')
                ->call('ask')
                ->call('generateResponse')
                ->assertSee('Non è stato possibile generare la risposta')
                ->assertDontSee('segreto');
        }

        $this->assertSame([], $responses);
        $this->assertDatabaseHas('messages', ['role' => 'human', 'content' => 'Salve']);
        $this->assertDatabaseMissing('messages', ['role' => 'ai']);
        Log::shouldHaveReceived('warning')->with('Generazione della risposta chat non riuscita.')->times(6);
    }

    public function test_la_cronologia_si_aggiorna_dopo_la_creazione_e_la_modifica_del_titolo(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $original = Conversation::create(['titolo' => 'Chat precedente', 'user_id' => $user->id]);
        Conversation::create(['titolo' => 'Chat privata', 'user_id' => User::factory()->create()->id]);

        $history = Livewire::test(ChatHistory::class, ['conversationId' => $original->id])
            ->assertSee('Chat precedente')
            ->assertDontSee('Chat privata');

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $original->id])
            ->call('newConversation');
        $newId = $chat->get('conversationId');
        $chat->assertDispatched('chat-history-updated', conversationId: $newId);

        $history->dispatch('chat-history-updated', conversationId: $newId)
            ->assertSee('Nuova Conversazione')
            ->assertSee(route('chat.index', ['conversationId' => $newId]))
            ->assertSet('conversationId', $newId)
            ->assertDontSee('Chat privata');

        Livewire::test(Chatbot::class)->assertSet('conversationId', $newId);

        $chat->set('conversationTitle', 'Viaggio in Italia')
            ->call('saveTitle')
            ->assertDispatched('chat-history-updated', conversationId: $newId);
        $history->dispatch('chat-history-updated', conversationId: $newId)
            ->assertSee('Viaggio in Italia')
            ->assertDontSee('Nuova Conversazione');
    }

    public function test_la_pagina_mostra_la_prima_chat_nella_cronologia(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/chat')->assertOk()->assertSee('Nuova Conversazione');
        $conversation = Conversation::where('user_id', auth()->id())->firstOrFail();
        $this->get('/chat')->assertSee(route('chat.index', ['conversationId' => $conversation->id]));
    }

    public function test_avviso_privacy_visibile_senza_bloccare_l_invio(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Chatbot::class)
            ->assertSee('Le chat sono salvate')
            ->assertSee('OpenAI')
            ->assertSee('SerpApi')
            ->assertSee('Usa i dati personali con cautela')
            ->set('currentMessage', 'Viaggio di prova')
            ->call('ask')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('messages', ['role' => 'human', 'content' => 'Viaggio di prova']);
    }

    public function test_avviso_privacy_puo_essere_chiuso_fino_al_ricaricamento(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(Chatbot::class)
            ->assertSee('Chiudi avviso privacy')
            ->set('showPrivacyNotice', false)
            ->assertDontSee('Le chat sono salvate')
            ->call('newConversation')
            ->assertDontSee('Le chat sono salvate');

        Livewire::test(Chatbot::class)->assertSee('Le chat sono salvate');
    }

    public function test_la_cronologia_mantiene_pin_e_limite_delle_chat_recenti(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $pinned = Conversation::create(['titolo' => 'Chat fissata', 'user_id' => $user->id]);
        $pinned->is_pinned = true;
        $pinned->save();
        for ($i = 1; $i <= 8; $i++) {
            Conversation::create(['titolo' => 'Chat '.$i, 'user_id' => $user->id]);
        }

        Livewire::test(ChatHistory::class)
            ->assertSeeInOrder(['Chat fissata', 'Chat 8', 'Chat 7'])
            ->assertDontSee('Chat 1');
    }
}
