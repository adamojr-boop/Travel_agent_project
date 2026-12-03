<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Artisan::command('usage:prune', function () {
    $count = DB::table('chat_usage')->where('created_at', '<', now()->subDays(30))->delete();
    $this->info("Rilevazioni eliminate: {$count}");
})->purpose('Elimina le rilevazioni dei consumi più vecchie di 30 giorni');

Artisan::command('usage:report {--user= : ID utente da esaminare} {--details : Mostra ogni richiesta}', function () {
    $userId = $this->option('user');
    if ($userId !== null && (! ctype_digit((string) $userId) || (int) $userId < 1)) {
        $this->error('Indica un ID utente numerico positivo.');
        return 1;
    }
    $query = DB::table('chat_usage')->where('created_at', '>=', now()->subDays(30));
    if ($userId !== null) {
        $query->where('user_id', (int) $userId);
    }
    if ($this->option('details')) {
        $rows = $query->orderBy('created_at')->get([
            'request_id', 'user_id', 'created_at', 'status', 'openai_calls', 'openai_failed',
            'openai_missing_usage', 'input_tokens', 'output_tokens', 'cached_input_tokens',
            'serpapi_calls', 'serpapi_failed',
        ]);
        $headers = ['Richiesta', 'Utente ID', 'Data', 'Stato', 'OpenAI', 'OpenAI errori', 'Token mancanti', 'Token input', 'Token output', 'Input cache', 'SerpApi', 'SerpApi errori'];
    } else {
        $rows = $query->selectRaw(
            'user_id, COUNT(*) AS requests, SUM(openai_calls) AS openai_calls, '
            .'SUM(openai_failed) AS openai_failed, SUM(openai_missing_usage) AS missing_usage, '
            .'SUM(input_tokens) AS input_tokens, SUM(output_tokens) AS output_tokens, '
            .'SUM(cached_input_tokens) AS cached_tokens, SUM(serpapi_calls) AS serpapi_calls, '
            .'SUM(serpapi_failed) AS serpapi_failed'
        )->groupBy('user_id')->orderBy('user_id')->get();
        $headers = ['Utente ID', 'Richieste', 'OpenAI', 'OpenAI errori', 'Token mancanti', 'Token input', 'Token output', 'Input cache', 'SerpApi', 'SerpApi errori'];
    }
    $this->table($headers, $rows->map(fn ($row) => (array) $row)->all());
    $this->line('Conteggi osservati, non fatture; token mancanti indica chiamate senza dati completi.');
})->purpose('Mostra i consumi rilevati negli ultimi 30 giorni');

Schedule::command('usage:prune')->daily();
