<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\Fornitore;
use App\Models\Itinerario;
use App\Models\User;
use App\Support\AgentIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_eliminazione_richiede_password_e_cancella_solo_i_dati_dell_utente(): void
    {
        $user = User::factory()->create([
            'password' => Hash::make('password-di-prova'),
            'remember_token' => 'token-di-prova',
            'email' => 'account@example.test',
        ]);
        $other = User::factory()->create();
        $conversation = Conversation::create(['titolo' => 'Chat', 'user_id' => $user->id]);
        $conversation->confirmed_stops = ['Roma'];
        $conversation->stop_proposal = ['id' => 'test-id', 'base_revision' => 0, 'tappe' => ['Milano']];
        $conversation->save();
        $message = $conversation->messages()->create(['role' => 'human', 'content' => 'Test']);
        $trip = Itinerario::create(['titolo' => 'Viaggio', 'user_id' => $user->id]);
        $supplier = Fornitore::create(['nome' => 'Hotel', 'ambito' => 'Alloggi', 'user_id' => $user->id]);
        $trip->fornitori()->attach($supplier->id);
        $day = $trip->giorni()->create(['numero' => 1]);
        $service = $day->servizi()->create(['tipo' => 'Accommodation', 'titolo' => 'Hotel', 'fornitore_id' => $supplier->id]);
        $entry = $trip->voci()->create(['descrizione' => 'Voce precedente', 'fornitore_id' => $supplier->id]);
        $otherTrip = Itinerario::create(['titolo' => 'Altro viaggio', 'user_id' => $other->id]);
        DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'test']);
        DB::table('initial_data_owner')->where('id', 1)->update(['user_id' => $user->id, 'claimed' => true]);
        $identity = AgentIdentity::issue($user->id);
        $this->actingAs($user);

        $this->get(route('account.delete'))->assertOk()->assertSee('Elimina definitivamente');
        $this->delete(route('account.destroy'), ['password' => 'errata'])->assertSessionHasErrors('password');
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('itinerari', ['id' => $trip->id]);

        $this->delete(route('account.destroy'), ['password' => 'password-di-prova'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('conversations', ['id' => $conversation->id]);
        $this->assertDatabaseMissing('messages', ['id' => $message->id]);
        $this->assertDatabaseMissing('itinerari', ['id' => $trip->id]);
        $this->assertDatabaseMissing('itinerario_giorni', ['id' => $day->id]);
        $this->assertDatabaseMissing('itinerario_servizi', ['id' => $service->id]);
        $this->assertDatabaseMissing('itinerario_voci', ['id' => $entry->id]);
        $this->assertDatabaseMissing('itinerario_fornitore', ['itinerario_id' => $trip->id, 'fornitore_id' => $supplier->id]);
        $this->assertDatabaseMissing('fornitori', ['id' => $supplier->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseHas('itinerari', ['id' => $otherTrip->id]);
        $this->assertDatabaseHas('initial_data_owner', ['id' => 1, 'user_id' => null, 'claimed' => true]);
        $this->getJson('/api/internal/fornitori', [
            'X-Internal-Token' => 'test-token', 'X-Agent-Identity' => $identity,
        ])->assertUnauthorized();

        $unclaimed = Itinerario::create(['titolo' => 'Non assegnato']);
        config(['services.registration.invite_code' => 'codice-test']);
        $this->post(route('register'), [
            'name' => 'nuovo-utente', 'password' => 'password-lunga-123',
            'password_confirmation' => 'password-lunga-123', 'invite_code' => 'codice-test',
        ])->assertRedirect(route('chat.index'));
        $this->assertNull($unclaimed->fresh()->user_id);
    }

    public function test_eliminazione_bloccata_se_un_fornitore_e_collegato_a_un_altro_utente(): void
    {
        $user = User::factory()->create(['password' => Hash::make('password-di-prova')]);
        $other = User::factory()->create();
        $supplier = Fornitore::create(['nome' => 'Hotel', 'ambito' => 'Alloggi', 'user_id' => $user->id]);
        $trip = Itinerario::create(['titolo' => 'Altro viaggio', 'user_id' => $other->id]);
        $trip->fornitori()->attach($supplier->id);
        $entry = $trip->voci()->create(['descrizione' => 'Voce', 'fornitore_id' => $supplier->id]);
        $day = $trip->giorni()->create(['numero' => 1]);
        $service = $day->servizi()->create(['tipo' => 'Accommodation', 'titolo' => 'Hotel', 'fornitore_id' => $supplier->id]);
        $this->actingAs($user);

        $this->delete(route('account.destroy'), ['password' => 'password-di-prova'])->assertSessionHasErrors('account');
        $trip->fornitori()->detach();
        $this->delete(route('account.destroy'), ['password' => 'password-di-prova'])->assertSessionHasErrors('account');
        $entry->delete();
        $this->delete(route('account.destroy'), ['password' => 'password-di-prova'])->assertSessionHasErrors('account');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('fornitori', ['id' => $supplier->id]);
        $this->assertDatabaseHas('itinerario_servizi', ['id' => $service->id, 'fornitore_id' => $supplier->id]);
        $this->assertAuthenticatedAs($user);
    }

    public function test_eliminazione_rimuove_le_sessioni_database_dell_utente(): void
    {
        config(['session.driver' => 'database']);
        $user = User::factory()->create(['password' => Hash::make('password-di-prova')]);
        $other = User::factory()->create();
        DB::table('sessions')->insert([
            ['id' => 'sessione-utente', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'sessione-altro', 'user_id' => $other->id, 'payload' => '', 'last_activity' => time()],
        ]);
        $this->actingAs($user);

        $this->delete(route('account.destroy'), ['password' => 'password-di-prova'])->assertRedirect(route('login'));
        $this->assertDatabaseMissing('sessions', ['id' => 'sessione-utente']);
        $this->assertDatabaseHas('sessions', ['id' => 'sessione-altro', 'user_id' => $other->id]);
    }

    public function test_eliminazione_richiede_autenticazione(): void
    {
        $this->delete(route('account.destroy'))->assertRedirect(route('login'));
    }
}
