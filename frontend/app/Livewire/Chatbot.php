<?php

namespace App\Livewire;

use Livewire\Component;
use Livewire\Attributes\Layout;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use JsonException;
use Livewire\Attributes\Locked;
use App\Support\AgentIdentity;
use App\Http\Controllers\Api\Internal\ItinerarioController;
use RuntimeException;

class Chatbot extends Component
{
    private const CHAT_REQUEST_LIMIT = 10;
    private const MESSAGE_MAX_LENGTH = 4000;

    public $currentMessage = '';
    public $userPrompt = '';
    #[Locked]
    public $chatMessages = [];
    #[Locked]
    public $conversationId;
    public $conversationTitle = '';
    public $isEditingTitle = false;
    public bool $showPrivacyNotice = true;
    public string $responseError = '';
    #[Locked]
    public array $confirmedStops = [];
    #[Locked]
    public ?array $stopProposal = null;
    #[Locked]
    public string $chatMode = 'privato';
    #[Locked]
    public bool $hasProfessionalProposal = false;
    #[Locked]
    public bool $hasReviewProgress = false;

    protected $messages = [
        'currentMessage.required' => 'Please enter a message',
        'currentMessage.max' => 'Il messaggio non può superare i 4.000 caratteri.'
    ];

    protected function rules(): array
    {
        return ['currentMessage' => 'required|string|max:'.self::MESSAGE_MAX_LENGTH];
    }

    public function updatedCurrentMessage(): void
    {
        if (is_string($this->currentMessage) && mb_strlen($this->currentMessage) > self::MESSAGE_MAX_LENGTH) {
            $this->validateOnly('currentMessage');
        } else {
            $this->resetValidation('currentMessage');
        }
    }

    public function mount($conversationId = null)
    {
        if ($conversationId) {
            $conversation = Conversation::where('user_id', auth()->id())->findOrFail($conversationId);
        } else {
            $conversation = Conversation::where('user_id', auth()->id())->latest()->orderByDesc('id')->first();
        }

        if (!$conversation) {
            $conversation = Conversation::create([
                'titolo' => 'Nuova Conversazione', 'user_id' => auth()->id(),
            ]);
        }

        $this->loadConversation($conversation);
    }

    public function loadConversation(Conversation $conversation)
    {
        abort_unless($conversation->user_id === auth()->id(), 404);
        $this->responseError = '';
        $this->conversationId = $conversation->id;
        $this->conversationTitle = $conversation->titolo ?? 'Nuova Conversazione';
        $this->chatMessages = [];
        $this->syncStops($conversation);

        $savedMessages = Message::where('conversation_id', $this->conversationId)
            ->orderBy('created_at', 'asc')
            ->get();

        foreach ($savedMessages as $msg) {
            $this->chatMessages[] = [
                'type' => $msg->role,
                'content' => $msg->content
            ];
        }
    }

    public function newConversation()
    {
        $conversation = Conversation::create([
            'titolo' => 'Nuova Conversazione', 'user_id' => auth()->id(),
        ]);

        $this->loadConversation($conversation);
        $this->dispatch('chat-history-updated', conversationId: $conversation->id);
    }

    public function clearCurrentChat()
    {
        $conversation = DB::transaction(function () {
            $conversation = Conversation::where('user_id', auth()->id())
                ->whereKey($this->conversationId)->lockForUpdate()->firstOrFail();
            Message::where('conversation_id', $conversation->id)->delete();
            $conversation->confirmed_stops = null;
            $conversation->return_stop_index = null;
            $conversation->stop_proposal = null;
            $conversation->professional_proposal = null;
            $conversation->review_progress = null;
            $conversation->stop_revision++;
            $conversation->save();
            return $conversation;
        });
        $this->chatMessages = [];
        $this->syncStops($conversation);
        session()->flash('message', 'Chat svuotata!');
    }

    private function syncStops(Conversation $conversation): void
    {
        $this->confirmedStops = $conversation->confirmed_stops ?? [];
        $this->stopProposal = $conversation->stop_proposal;
        $this->chatMode = $conversation->chat_mode ?? 'privato';
        $this->hasProfessionalProposal = $conversation->professional_proposal !== null;
        $this->hasReviewProgress = $conversation->review_progress !== null;
    }

    public function setChatMode(string $mode): void
    {
        Validator::make(['mode' => $mode], ['mode' => ['required', Rule::in(['privato', 'professionale'])]])->validate();
        $conversation = DB::transaction(function () use ($mode) {
            $current = Conversation::where('user_id', auth()->id())
                ->whereKey($this->conversationId)->lockForUpdate()->firstOrFail();
            if ($current->chat_mode !== $mode) {
                $current->chat_mode = $mode;
                $current->stop_revision++;
                $current->save();
            }
            return $current;
        });
        $this->syncStops($conversation);
    }

    public function discardReviewProgress(): void
    {
        $conversation = DB::transaction(function () {
            $current = Conversation::where('user_id', auth()->id())
                ->whereKey($this->conversationId)->lockForUpdate()->firstOrFail();
            if ($current->chat_mode !== 'professionale' || $current->professional_proposal === null) {
                throw ValidationException::withMessages(['proposal' => 'Nessuna revisione disponibile.']);
            }
            if ($current->review_progress !== null) {
                $current->review_progress = null;
                $current->stop_revision++;
                $current->save();
            }
            return $current;
        });
        $this->syncStops($conversation);
    }

    public function startEditingTitle()
    {
        $this->isEditingTitle = true;
    }

    public function saveTitle()
    {
        $this->ownedConversation();
        if (!empty($this->conversationTitle)) {
            Conversation::where('id', $this->conversationId)->update([
                'titolo' => $this->conversationTitle
            ]);
            $this->dispatch('chat-history-updated', conversationId: $this->conversationId);
        }
        $this->isEditingTitle = false;
    }

    public function ask()
    {
        $this->ownedConversation();
        $this->validate();
        $this->responseError = '';

        if (!$this->allowChatRequest(false)) {
            return;
        }

        $userText = $this->currentMessage;

        $this->chatMessages[] = [
            'type' => 'human',
            'content' => $userText
        ];

        Message::create([
            'conversation_id' => $this->conversationId,
            'role' => 'human',
            'content' => $userText
        ]);

        $this->userPrompt = $userText;
        $this->currentMessage = '';

        $this->js('$wire.generateResponse');
    }

    public function generateResponse()
    {
        $conversation = $this->ownedConversation();
        $this->responseError = '';

        if (($conversation->chat_mode ?? 'privato') !== $this->chatMode) {
            $this->responseError = 'La modalità della chat è cambiata. Ricarica la chat e riprova.';
            return;
        }

        if (!$this->allowChatRequest(true)) {
            return;
        }

        $fastApiUrl = config('services.fastapi.url', env('FASTAPI_URL', 'http://127.0.0.1:8000'));
        try {
            $response = Http::timeout(120)
                ->withOptions(['stream' => true])
                ->withHeaders(['X-Agent-Identity' => AgentIdentity::issue(auth()->id())])
                ->post($fastApiUrl . "/chat/travel-agent/stream", [
                    'messages' => $this->chatMessages,
                    'confirmed_stops' => $this->chatMode === 'privato' ? ($conversation->confirmed_stops ?? []) : [],
                    'return_stop_index' => $this->chatMode === 'privato' ? $conversation->return_stop_index : null,
                    'mode' => $this->chatMode,
                    'professional_proposal' => $this->chatMode === 'professionale' ? $conversation->professional_proposal : null,
                    'review_in_progress' => $this->chatMode === 'professionale' && $conversation->review_progress !== null,
                ]);
            $response->throw();

            $body = $response->toPsrResponse()->getBody();
            $full = '';
            $pending = '';
            $done = false;
            $updatedStops = null;
            $returnPointChanged = false;
            $updatedReturnPoint = null;
            $professionalProposal = null;

            while (!$body->eof()) {
                $pending .= $body->read(1024);
                while (($newline = strpos($pending, "\n")) !== false) {
                    $line = substr($pending, 0, $newline);
                    $pending = substr($pending, $newline + 1);
                    $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($event) || $done || !isset($event['type'])) {
                        throw new RuntimeException('Invalid chat stream.');
                    }
                    if ($event['type'] === 'chunk' && isset($event['content']) && is_string($event['content'])) {
                        $full .= $event['content'];
                        $this->stream(to: 'answer', content: $event['content']);
                    } elseif ($event['type'] === 'replace' && isset($event['content']) && is_string($event['content'])) {
                        $full = $event['content'];
                        $this->stream(to: 'answer', content: $event['content'], replace: true);
                    } elseif ($event['type'] === 'stops_update') {
                        if ($this->chatMode !== 'privato') {
                            throw new RuntimeException('Unexpected stop update in professional mode.');
                        }
                        if ($updatedStops !== null || $returnPointChanged) {
                            throw new RuntimeException('Multiple stop updates.');
                        }
                        $validator = Validator::make($event, [
                            'tappe' => ['present', 'array', 'max:50'],
                            'tappe.*' => ['required', 'string', 'max:200'],
                        ]);
                        if ($validator->fails() || !array_is_list($event['tappe'])) {
                            throw new RuntimeException('Invalid stop proposal.');
                        }
                        $updatedStops = array_map('trim', $event['tappe']);
                        if (in_array('', $updatedStops, true)) {
                            throw new RuntimeException('Invalid stop update.');
                        }
                        $updatedReturnPoint = $event['indice_ritorno'] ?? null;
                        if ($updatedReturnPoint !== null && (!is_int($updatedReturnPoint)
                            || $updatedReturnPoint <= 0 || $updatedReturnPoint >= count($updatedStops) - 1)) {
                            throw new RuntimeException('Invalid return point.');
                        }
                        $returnPointChanged = true;
                    } elseif ($event['type'] === 'return_point') {
                        if ($this->chatMode !== 'privato') {
                            throw new RuntimeException('Unexpected return point in professional mode.');
                        }
                        $point = $event['indice_ritorno'] ?? null;
                        if ($returnPointChanged || $updatedStops !== null || !is_int($point)
                            || $point <= 0 || $point >= count($conversation->confirmed_stops ?? []) - 1) {
                            throw new RuntimeException('Invalid return point.');
                        }
                        $updatedReturnPoint = $point;
                        $returnPointChanged = true;
                    } elseif ($event['type'] === 'professional_proposal') {
                        if ($this->chatMode !== 'professionale' || $professionalProposal !== null || $conversation->review_progress !== null) {
                            throw new RuntimeException('Unexpected professional proposal.');
                        }
                        $validator = Validator::make($event, [
                            'proposal' => ['required', 'array'],
                            'proposal.titolo' => ['required', 'string', 'max:255'],
                            'proposal.type' => ['required', Rule::in(['trip', 'wedding'])],
                            'proposal.data_inizio' => ['required', 'date_format:Y-m-d'],
                            'proposal.data_fine' => ['required', 'date_format:Y-m-d', 'after_or_equal:proposal.data_inizio'],
                            'proposal.persone' => ['nullable', 'integer', 'min:1'],
                            'proposal.valuta' => ['nullable', 'string', 'size:3'],
                            'proposal.giorni' => ['required', 'array', 'min:1'],
                            'proposal.giorni.*.numero' => ['required', 'integer', 'min:1'],
                            'proposal.giorni.*.data' => ['nullable', 'date_format:Y-m-d'],
                            'proposal.giorni.*.citta' => ['nullable', 'string', 'max:255'],
                            'proposal.giorni.*.intro' => ['nullable', 'string'],
                            'proposal.giorni.*.servizi' => ['present', 'array'],
                            'proposal.giorni.*.servizi.*.tipo' => ['required', Rule::in(ItinerarioController::TIPI_SERVIZIO)],
                            'proposal.giorni.*.servizi.*.titolo' => ['required', 'string', 'max:255'],
                            'proposal.giorni.*.servizi.*.opzione' => ['nullable', 'integer', 'min:1'],
                            'proposal.giorni.*.servizi.*.opzionale' => ['boolean'],
                            'proposal.giorni.*.servizi.*.descrizione' => ['nullable', 'string'],
                            'proposal.giorni.*.servizi.*.partecipanti' => ['nullable', 'integer', 'min:1'],
                            'proposal.giorni.*.servizi.*.durata' => ['nullable', 'string', 'max:50'],
                            'proposal.giorni.*.servizi.*.notti' => ['nullable', 'integer', 'min:1'],
                            'proposal.giorni.*.servizi.*.inclusioni' => ['nullable', 'array'],
                            'proposal.giorni.*.servizi.*.inclusioni.*' => ['string'],
                            'proposal.giorni.*.servizi.*.esclusioni' => ['nullable', 'array'],
                            'proposal.giorni.*.servizi.*.esclusioni.*' => ['string'],
                            'proposal.giorni.*.servizi.*.prezzo_a_persona' => ['nullable', 'numeric', 'min:0'],
                            'proposal.giorni.*.servizi.*.valuta' => ['nullable', 'string', 'size:3'],
                            'proposal.giorni.*.servizi.*.fornitore' => ['nullable', 'string', 'max:255'],
                        ]);
                        if ($validator->fails() || !array_is_list($event['proposal']['giorni'])) {
                            throw new RuntimeException('Invalid professional proposal.');
                        }
                        foreach ($event['proposal']['giorni'] as $day) {
                            if (!array_is_list($day['servizi'])) {
                                throw new RuntimeException('Invalid proposal services.');
                            }
                        }
                        $professionalProposal = $validator->validated()['proposal'];
                    } elseif ($event['type'] === 'done') {
                        $done = true;
                    } else {
                        throw new RuntimeException('Chat stream failed.');
                    }
                }
            }
            if (!$done || $pending !== '') {
                throw new RuntimeException('Incomplete chat stream.');
            }
            $updated = DB::transaction(function () use ($conversation, $updatedStops, $returnPointChanged, $updatedReturnPoint, $professionalProposal, $full) {
                $current = Conversation::where('user_id', auth()->id())
                    ->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                if ($current->stop_revision !== $conversation->stop_revision) {
                    throw new RuntimeException('Stop state changed during generation.');
                }
                if (($updatedStops !== null && ($updatedStops !== ($current->confirmed_stops ?? []) || $current->stop_proposal !== null))
                    || ($returnPointChanged && $updatedReturnPoint !== $current->return_stop_index)
                    || ($professionalProposal !== null && $professionalProposal !== $current->professional_proposal)) {
                    $current->stop_revision++;
                    if ($updatedStops !== null) {
                        $current->confirmed_stops = $updatedStops;
                        $current->stop_proposal = null;
                    }
                    if ($returnPointChanged) {
                        $current->return_stop_index = $updatedReturnPoint;
                    }
                    if ($professionalProposal !== null) {
                        $current->professional_proposal = $professionalProposal;
                    }
                    $current->save();
                }
                Message::create([
                    'conversation_id' => $current->id,
                    'role' => 'ai',
                    'content' => $full,
                ]);
                return $current;
            });
        } catch (ConnectionException|RequestException|JsonException|RuntimeException $exception) {
            Log::warning('Generazione della risposta chat non riuscita.');
            $this->responseError = 'Non è stato possibile generare la risposta. Il tuo messaggio è stato salvato. Se hai richiesto il salvataggio di un itinerario, controlla prima se è stato creato.';
            return;
        }

        $this->chatMessages[] = [
            'type' => 'ai',
            'content' => $full
        ];
        $this->syncStops($updated);
    }

    public function render()
    {
        $this->dispatch('scrollChatToBottom');
        
        return view('livewire.chatbot')->layout('components.layout');
    }

    private function ownedConversation(): Conversation
    {
        return Conversation::where('user_id', auth()->id())->findOrFail($this->conversationId);
    }

    private function rateLimitKey(): string
    {
        return 'chat-response:user:'.auth()->id();
    }

    private function allowChatRequest(bool $consume): bool
    {
        try {
            return Cache::store(config('cache.limiter'))
                ->lock($this->rateLimitKey().':lock', 10)
                ->block(3, function () use ($consume) {
                    if (RateLimiter::tooManyAttempts($this->rateLimitKey(), self::CHAT_REQUEST_LIMIT)) {
                        $seconds = max(1, RateLimiter::availableIn($this->rateLimitKey()));
                        $this->responseError = "Hai raggiunto il limite di 10 richieste al minuto. Riprova tra {$seconds} secondi.";
                        if ($consume) {
                            $this->responseError .= ' Il messaggio potrebbe essere già stato salvato.';
                        }
                        return false;
                    }

                    if ($consume) {
                        RateLimiter::hit($this->rateLimitKey(), 60);
                    }
                    return true;
                });
        } catch (LockTimeoutException $exception) {
            Log::warning('Verifica del limite chat non disponibile.');
            $this->responseError = 'Non è possibile verificare il limite delle richieste. Riprova tra qualche secondo.';
            return false;
        }
    }
}