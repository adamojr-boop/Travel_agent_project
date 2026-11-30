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
        $this->ownedConversation();
        Message::where('conversation_id', $this->conversationId)->delete();
        $this->chatMessages = [];
        session()->flash('message', 'Chat svuotata!');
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
        $this->ownedConversation();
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
                    'messages' => $this->chatMessages
                ]);
            $response->throw();

            $body = $response->toPsrResponse()->getBody();
            $full = '';
            $pending = '';
            $done = false;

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
        } catch (ConnectionException|RequestException|JsonException|RuntimeException $exception) {
            Log::warning('Generazione della risposta chat non riuscita.');
            $this->responseError = 'Non è stato possibile generare la risposta. Il tuo messaggio è stato salvato. Se hai richiesto il salvataggio di un itinerario, controlla prima se è stato creato.';
            return;
        }

        $this->chatMessages[] = [
            'type' => 'ai',
            'content' => $full
        ];

        Message::create([
            'conversation_id' => $this->conversationId,
            'role' => 'ai',
            'content' => $full
        ]);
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