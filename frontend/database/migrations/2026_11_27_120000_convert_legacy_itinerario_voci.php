<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            DB::table('itinerari')
                ->whereExists(function ($query) {
                    $query->selectRaw('1')->from('itinerario_voci')
                        ->whereColumn('itinerario_voci.itinerario_id', 'itinerari.id');
                })
                ->orderBy('id')
                ->chunkById(100, function ($itinerari) {
                    foreach ($itinerari as $itinerario) {
                        if (DB::table('itinerario_giorni')->where('itinerario_id', $itinerario->id)->exists()) {
                            throw new RuntimeException("Conversione bloccata: l'itinerario {$itinerario->id} contiene già giorni e vecchie voci. Verificare i dati prima di procedere.");
                        }

                        $voci = DB::table('itinerario_voci')
                            ->leftJoin('fornitori', 'fornitori.id', '=', 'itinerario_voci.fornitore_id')
                            ->where('itinerario_voci.itinerario_id', $itinerario->id)
                            ->orderBy('itinerario_voci.id')
                            ->select('itinerario_voci.*', 'fornitori.user_id as fornitore_user_id')
                            ->get();

                        if ($voci->count() > 65535) {
                            throw new RuntimeException("Conversione bloccata: troppe voci nell'itinerario {$itinerario->id}.");
                        }

                        foreach ($voci as $voce) {
                            if (trim($voce->descrizione) === '' || $voce->quantita_persone < 1 || $voce->quantita_persone > 65535
                                || $voce->prezzo_a_persona < 0
                                || ($voce->fornitore_id !== null && $itinerario->user_id != $voce->fornitore_user_id)) {
                                throw new RuntimeException("Conversione bloccata: verificare la voce {$voce->id} e il suo fornitore.");
                            }
                        }

                        $giornoId = DB::table('itinerario_giorni')->insertGetId([
                            'itinerario_id' => $itinerario->id,
                            'numero' => 1,
                            'data' => $itinerario->data_inizio,
                            'intro' => 'Giorno provvisorio: verificare la data e la collocazione dei servizi.',
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);

                        foreach ($voci as $index => $voce) {
                            DB::table('itinerario_servizi')->insert([
                                'giorno_id' => $giornoId,
                                'fornitore_id' => $voce->fornitore_id,
                                'ordine' => $index + 1,
                                'tipo' => 'Da classificare',
                                'titolo' => $voce->descrizione,
                                'partecipanti' => $voce->quantita_persone,
                                'prezzo_a_persona' => $voce->prezzo_a_persona,
                                'created_at' => $voce->created_at,
                                'updated_at' => $voce->updated_at,
                            ]);
                        }
                    }
                });
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback della conversione bloccato: i servizi potrebbero essere stati modificati. Ripristinare un backup dopo aver valutato la perdita dei dati.');
    }
};
