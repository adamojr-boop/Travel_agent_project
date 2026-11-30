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
use Illuminate\Support\Str;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use JsonException;
use Livewire\Attributes\Locked;
use App\Support\AgentIdentity;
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
    public string $stopFeedback = '';
    #[Locked]
    public array $confirmedStops = [];
    #[Locked]
    public ?array $stopProposal = null;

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
        $this->stopFeedback = '';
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
            $conversation->stop_proposal = null;
            $conversation->stop_revision++;
            $conversation->save();
            return $conversation;
        });
        $this->chatMessages = [];
        $this->syncStops($conversation);
        $this->stopFeedback = '';
        session()->flash('message', 'Chat svuotata!');
    }

    public function confirmStopProposal(string $id): void
    {
        $this->resolveStopProposal($id, true);
    }

    public function cancelStopProposal(string $id): void
    {
        $this->resolveStopProposal($id, false);
    }

    private function resolveStopProposal(string $id, bool $confirm): void
    {
        $result = DB::transaction(function () use ($id, $confirm) {
            $conversation = Conversation::where('user_id', auth()->id())
                ->whereKey($this->conversationId)->lockForUpdate()->firstOrFail();
            $proposal = $conversation->stop_proposal;
            if (!is_array($proposal) || ($proposal['id'] ?? null) !== $id
                || ($proposal['base_revision'] ?? null) !== $conversation->stop_revision) {
                return [$conversation, null];
            }

            if ($confirm) {
                $conversation->confirmed_stops = $proposal['tappe'];
            }
            $conversation->stop_revision++;
            $conversation->stop_proposal = null;
            $conversation->save();
            $message = $confirm
                ? 'Ho confermato le tappe della proposta.'
                : 'Ho annullato la proposta di modifica delle tappe.';
            Message::create(['conversation_id' => $conversation->id, 'role' => 'human', 'content' => $message]);
            return [$conversation, $message];
        });

        [$conversation, $message] = $result;
        $this->syncStops($conversation);
        if ($message === null) {
            $this->stopFeedback = 'Questa proposta non è più attuale. Controlla la proposta mostrata.';
            return;
        }
        $this->stopFeedback = $confirm ? 'Tappe confermate.' : 'Proposta annullata; le tappe confermate restano invariate.';
        $this->chatMessages[] = ['type' => 'human', 'content' => $message];
        $this->userPrompt = $message;
        $this->js('$wire.generateResponse');
    }

    private function syncStops(Conversation $conversation): void
    {
        $this->confirmedStops = $conversation->confirmed_stops ?? [];
        $this->stopProposal = $conversation->stop_proposal;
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
        $this->stopFeedback = '';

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
                    'confirmed_stops' => $conversation->confirmed_stops ?? [],
                ]);
            $response->throw();

            $body = $response->toPsrResponse()->getBody();
            $full = '';
            $pending = '';
            $done = false;
            $proposedStops = null;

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
                    } elseif ($event['type'] === 'stop_proposal') {
                        $validator = Validator::make($event, [
                            'tappe' => ['present', 'array', 'max:50'],
                            'tappe.*' => ['required', 'string', 'max:200'],
                        ]);
                        if ($validator->fails() || !array_is_list($event['tappe'])) {
                            throw new RuntimeException('Invalid stop proposal.');
                        }
                        $proposedStops = array_map('trim', $event['tappe']);
                        if (in_array('', $proposedStops, true)) {
                            throw new RuntimeException('Invalid stop proposal.');
                        }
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
            $updated = DB::transaction(function () use ($conversation, $proposedStops, $full) {
                $current = Conversation::where('user_id', auth()->id())
                    ->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
                if ($current->stop_revision !== $conversation->stop_revision) {
                    throw new RuntimeException('Stop state changed during generation.');
                }
                if ($proposedStops !== null) {
                    if ($proposedStops !== ($current->confirmed_stops ?? [])) {
                        $current->stop_revision++;
                        $current->stop_proposal = [
                            'id' => (string) Str::uuid(),
                            'base_revision' => $current->stop_revision,
                            'tappe' => $proposedStops,
                        ];
                        $current->save();
                    } elseif ($current->stop_proposal !== null) {
                        $current->stop_revision++;
                        $current->stop_proposal = null;
                        $current->save();
                    }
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