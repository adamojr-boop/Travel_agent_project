<?php

namespace Tests\Feature;

use App\Livewire\Chatbot;
use App\Livewire\ChatHistory;
use App\Models\Conversation;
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

    public function test_le_tappe_cambiano_solo_dopo_la_conferma_e_vengono_inviate_al_bot(): void
    {
        $this->actingAs(User::factory()->create());
        $events = [
            json_encode(['type' => 'stop_proposal', 'tappe' => ['Roma', 'Ristorante A']]),
            json_encode(['type' => 'chunk', 'content' => 'Controlla la proposta.']),
            json_encode(['type' => 'done']),
        ];
        Http::fakeSequence()->push(implode("\n", $events)."\n")->push("{\"type\":\"done\"}\n");

        $chat = Livewire::test(Chatbot::class)
            ->set('currentMessage', 'Scegliamo Roma e il ristorante A')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Proposta di tappe da confermare')
            ->assertSee('Ristorante A')
            ->assertSet('confirmedStops', []);
        $id = $chat->get('stopProposal')['id'];
        $chat->call('confirmStopProposal', $id)
            ->assertSet('confirmedStops', ['Roma', 'Ristorante A'])
            ->assertSet('stopProposal', null)
            ->assertSee('Tappe confermate.')
            ->call('generateResponse');

        Http::assertSent(fn ($request) => $request['confirmed_stops'] === ['Roma', 'Ristorante A']);
        $conversation = Conversation::findOrFail($chat->get('conversationId'));
        $this->assertSame(['Roma', 'Ristorante A'], $conversation->confirmed_stops);
        $this->assertNull($conversation->stop_proposal);
    }

    public function test_annullare_una_modifica_mantiene_le_scelte_e_la_proposta_scaduta_non_si_applica(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma', 'Ristorante A'];
        $conversation->save();
        Http::fake(['*' => Http::response(
            json_encode(['type' => 'stop_proposal', 'tappe' => ['Roma', 'Ristorante B']])."\n"
            ."{\"type\":\"done\"}\n"
        )]);

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Proponi il ristorante B')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Ristorante B')
            ->assertSet('confirmedStops', ['Roma', 'Ristorante A']);
        $id = $chat->get('stopProposal')['id'];
        $chat->call('cancelStopProposal', $id)
            ->assertSet('confirmedStops', ['Roma', 'Ristorante A'])
            ->assertSet('stopProposal', null)
            ->call('confirmStopProposal', $id)
            ->assertSee('Questa proposta non è più attuale');
        $this->assertSame(['Roma', 'Ristorante A'], $conversation->fresh()->confirmed_stops);
    }

    public function test_una_proposta_di_un_altra_chat_non_puo_essere_confermata(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $conversation = Conversation::create(['titolo' => 'Privata', 'user_id' => $first->id]);
        $conversation->stop_proposal = ['id' => 'test-id', 'base_revision' => 0, 'tappe' => ['Roma']];
        $conversation->save();
        $this->actingAs($second);

        Livewire::test(Chatbot::class)->call('confirmStopProposal', 'test-id')
            ->assertSee('Questa proposta non è più attuale');
        $this->assertNull($conversation->fresh()->confirmed_stops);
        $this->assertNotNull($conversation->fresh()->stop_proposal);
    }

    public function test_tappe_e_proposte_non_possono_essere_manomesse_dal_client(): void
    {
        $this->actingAs(User::factory()->create());
        $this->expectException(CannotUpdateLockedPropertyException::class);
        Livewire::test(Chatbot::class)->set('confirmedStops', ['Tappa inventata']);
    }

    public function test_rimozione_di_tutte_le_tappe_richiede_approvazione(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma'];
        $conversation->save();
        Http::fake(['*' => Http::response("{\"type\":\"stop_proposal\",\"tappe\":[]}\n{\"type\":\"done\"}\n")]);

        $chat = Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Togli tutte le tappe')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('La proposta rimuove tutte le tappe confermate.')
            ->assertSet('confirmedStops', ['Roma']);
        $chat->call('confirmStopProposal', $chat->get('stopProposal')['id'])
            ->assertSet('confirmedStops', []);
        $this->assertSame([], $conversation->fresh()->confirmed_stops);
    }

    public function test_proposta_non_valida_non_sostituisce_quella_salvata(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $proposal = ['id' => 'test-id', 'base_revision' => 0, 'tappe' => ['Roma']];
        $conversation->stop_proposal = $proposal;
        $conversation->save();
        Http::fake(['*' => Http::response("{\"type\":\"stop_proposal\",\"tappe\":[\"   \"]}\n{\"type\":\"done\"}\n")]);

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Aggiorna')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta');
        $this->assertSame($proposal, $conversation->fresh()->stop_proposal);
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

    public function test_una_risposta_basata_su_tappe_non_piu_attuali_non_salva_la_proposta(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $conversation = Conversation::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        Http::fake(function () use ($conversation) {
            $conversation->stop_revision++;
            $conversation->save();
            return Http::response(json_encode(['type' => 'stop_proposal', 'tappe' => ['Roma']])."\n"
                ."{\"type\":\"done\"}\n");
        });

        Livewire::test(Chatbot::class, ['conversationId' => $conversation->id])
            ->set('currentMessage', 'Proponi Roma')
            ->call('ask')
            ->call('generateResponse')
            ->assertSee('Non è stato possibile generare la risposta')
            ->assertSet('stopProposal', null);
        $this->assertNull($conversation->fresh()->stop_proposal);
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
