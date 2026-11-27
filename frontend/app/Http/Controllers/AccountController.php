<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class AccountController extends Controller
{
    public function show()
    {
        return view('auth.delete-account');
    }

    public function destroy(Request $request)
    {
        $request->validate(['password' => ['required', 'current_password']]);
        $user = $request->user();
        $sessionConnection = config('session.connection') ?: config('database.default');

        if (config('session.driver') === 'database' && $sessionConnection !== config('database.default')) {
            throw new RuntimeException('Eliminazione non disponibile: le sessioni usano una connessione database separata.');
        }

        DB::transaction(function () use ($user) {
            $owner = DB::table('initial_data_owner')->where('id', 1)->lockForUpdate()->first();
            if (! $owner) {
                throw new RuntimeException('Stato dei dati iniziali non disponibile.');
            }

            if (! DB::table('users')->where('id', $user->id)->lockForUpdate()->first(['id'])) {
                throw new RuntimeException('Account non più disponibile.');
            }
            DB::table('fornitori')->where('user_id', $user->id)->lockForUpdate()->get(['id']);

            if ($this->hasExternalSupplierReferences($user->id)) {
                throw ValidationException::withMessages([
                    'account' => 'Impossibile eliminare l’account: alcuni fornitori sono collegati a dati di altri utenti. Contatta l’assistenza.',
                ]);
            }

            if ((int) $owner->user_id === $user->id) {
                DB::table('initial_data_owner')->where('id', 1)->update(['user_id' => null, 'claimed' => true]);
            }

            DB::table('conversations')->where('user_id', $user->id)->delete();
            DB::table('itinerari')->where('user_id', $user->id)->delete();
            DB::table('fornitori')->where('user_id', $user->id)->delete();

            if ($user->email !== null) {
                DB::table(config('auth.passwords.users.table'))->where('email', $user->email)->delete();
            }
            if (config('session.driver') === 'database') {
                DB::table(config('session.table'))->where('user_id', $user->id)->delete();
            }

            $user->delete();
        });

        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'Account e dati associati eliminati.');
    }

    private function hasExternalSupplierReferences(int $userId): bool
    {
        $suppliers = DB::table('fornitori')->select('id')->where('user_id', $userId);
        $otherOwner = function (Builder $query) use ($userId) {
            $query->where('itinerari.user_id', '!=', $userId)->orWhereNull('itinerari.user_id');
        };

        return DB::table('itinerario_fornitore')
            ->join('itinerari', 'itinerari.id', '=', 'itinerario_fornitore.itinerario_id')
            ->whereIn('itinerario_fornitore.fornitore_id', $suppliers)
            ->where($otherOwner)->exists()
            || DB::table('itinerario_voci')
                ->join('itinerari', 'itinerari.id', '=', 'itinerario_voci.itinerario_id')
                ->whereIn('itinerario_voci.fornitore_id', $suppliers)
                ->where($otherOwner)->exists()
            || DB::table('itinerario_servizi')
                ->join('itinerario_giorni', 'itinerario_giorni.id', '=', 'itinerario_servizi.giorno_id')
                ->join('itinerari', 'itinerari.id', '=', 'itinerario_giorni.itinerario_id')
                ->whereIn('itinerario_servizi.fornitore_id', $suppliers)
                ->where($otherOwner)->exists();
    }
}
