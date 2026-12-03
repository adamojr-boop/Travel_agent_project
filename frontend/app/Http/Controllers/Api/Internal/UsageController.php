<?php

namespace App\Http\Controllers\Api\Internal;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UsageController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'status' => ['required', Rule::in(['completed', 'failed', 'interrupted'])],
            'openai_calls' => ['required', 'integer', 'min:0', 'max:1000000'],
            'openai_failed' => ['required', 'integer', 'min:0', 'lte:openai_calls'],
            'openai_missing_usage' => ['required', 'integer', 'min:0', 'lte:openai_calls'],
            'input_tokens' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'output_tokens' => ['required', 'integer', 'min:0', 'max:1000000000'],
            'cached_input_tokens' => ['required', 'integer', 'min:0', 'lte:input_tokens'],
            'serpapi_calls' => ['required', 'integer', 'min:0', 'max:1000000'],
            'serpapi_failed' => ['required', 'integer', 'min:0', 'lte:serpapi_calls'],
        ]);
        DB::table('chat_usage')->where('created_at', '<', now()->subDays(30))->delete();
        DB::table('chat_usage')->insert([
            ...$data, 'user_id' => $request->attributes->get('agent_user_id'), 'created_at' => now(),
        ]);

        return response()->json(['saved' => true], 201);
    }
}
