<?php

namespace EduLazaro\Laragents;

use EduLazaro\Laragents\Concerns\ResolvesRedactor;
use EduLazaro\Laragents\Contracts\ChatClient;
use EduLazaro\Laragents\Jobs\DistilMemories;
use EduLazaro\Laragents\Models\ChatMessage;
use EduLazaro\Laragents\Models\ChatSession;
use EduLazaro\Laragents\Tools\Tool;
use EduLazaro\Laragents\Tools\ToolRegistry;
use Illuminate\Support\Facades\Log;

/**
 * Turns a stored session into the message array a provider gets, summarising the old
 * turns once the replay outgrows its token budget.
 *
 * The problem it solves: every turn replays the whole conversation, so a long chat costs
 * more and more for input alone until it hits the context limit. Compression trades the
 * older turns for a summary, once, and reuses it from then on.
 *
 * Two things it does NOT do, on purpose:
 *
 *   - It never compresses the most recent messages. Whatever the budget says, the last
 *     few turns go through verbatim, because that is where the thread of the exchange
 *     lives and a summary of "what we just said" is where these systems get vague.
 *   - It never touches tool calls or their results. Those belong to the turn that
 *     produced them; replaying them across turns is how a loop starts re-reading its own
 *     plumbing. The exception is a tool that says its result is the subject rather than a
 *     step towards it (`Tool::persistsInHistory()`): a hand of cards dealt, a set of
 *     matches computed. Those come through as the call and result they were written as,
 *     and are never summarised: an old one is dropped instead, except the latest of each
 *     tool, which is what is still on the table.
 */
class HistoryCompressor
{
    use ResolvesRedactor;

    /** @var array<int, string>|null Resolved once per instance. */
    private ?array $persistent = null;

    /**
     * @param ChatClient $client
     * @param string|null $model Null reads `laragents.chat.summary_model`, see summaryModel().
     * @param string|null $language Null reads `laragents.chat.summary_language`.
     * @return void
     */
    public function __construct(
        protected ChatClient $client,
        protected ?string $model = null,
        protected ?string $language = null,
        /** Which tools keep their results. Null resolves the container's registry. */
        protected ?ToolRegistry $tools = null,
    ) {}

    /**
     * Who writes the summary: what was passed, then the config, then a cheap model of the
     * bound client's provider, since this is summarising and not the conversation.
     *
     * Not one fixed default. `gpt-4o-mini` sent through the Anthropic client is a model it
     * does not serve, the call fails, the failure keeps the previous summary, and a long
     * chat on Claude quietly stopped being summarised.
     *
     * @return string
     */
    protected function summaryModel(): string
    {
        return $this->model
            ?: (config('laragents.chat.summary_model') ?: ModelCapabilities::cheapModelFor($this->client));
    }

    /**
     * The calls to persistent tools, each with the assistant turn that made it, oldest first.
     *
     * A result goes back as the pair it was written as: the assistant message carrying the
     * call, and the tool message answering it by id. A result on its own is rejected by
     * every provider (OpenAI wants the call right before it, Anthropic a `tool_use` with the
     * same id), so one whose call cannot be found is left out rather than sent broken.
     *
     * @param ChatSession $session
     * @return array<int, array{parent: ChatMessage, results: array<int, ChatMessage>}> Keyed by the parent's id.
     */
    protected function keptCalls(ChatSession $session): array
    {
        $persistent = $this->persistentTools();

        if ($persistent === []) {
            return [];
        }

        $results = $session->messages()
            ->where('role', 'tool')
            ->whereIn('metadata->tool_name', $persistent)
            ->orderBy('id')
            ->get();

        $calls = [];

        foreach ($results as $result) {
            $callId = $result->metadata['tool_call_id'] ?? null;

            if (! $callId) {
                continue;
            }

            // The loop stores the assistant turn right before its results, so the closest
            // assistant message before a result is the one that asked for it.
            $parent = $session->messages()
                ->where('role', 'assistant')
                ->where('id', '<', $result->id)
                ->orderByDesc('id')
                ->first();

            $asked = collect($parent?->metadata['tool_calls'] ?? [])
                ->contains(fn ($call) => ($call['id'] ?? null) === $callId);

            if (! $asked) {
                continue;
            }

            $calls[$parent->id] ??= ['parent' => $parent, 'results' => []];
            $calls[$parent->id]['results'][] = $result;
        }

        return $calls;
    }

    /**
     * The kept calls that travel: all of them from the start of the verbatim window on, and
     * the latest of each tool even when it fell behind it.
     *
     * The older ones are DROPPED, not summarised. A summary is where a hand of cards loses a
     * card, while leaving out a hand dealt twenty messages ago invents nothing: by then it is
     * no longer the subject. The latest one of each tool still is, so it always goes. That
     * puts a ceiling on what persists: the recent turns plus one call per tool.
     *
     * @param array<int, array{parent: ChatMessage, results: array<int, ChatMessage>}> $calls
     * @param int|null $windowStart Id of the first message going through verbatim, if any.
     * @return array<int, array{parent: ChatMessage, results: array<int, ChatMessage>}>
     */
    protected function keptToSend(array $calls, ?int $windowStart): array
    {
        $latest = [];

        foreach ($calls as $parentId => $call) {
            foreach ($call['results'] as $result) {
                $latest[$result->metadata['tool_name']] = $result->id;
            }
        }

        $sent = [];

        foreach ($calls as $parentId => $call) {
            $inWindow = $windowStart !== null && $parentId >= $windowStart;

            $results = array_values(array_filter(
                $call['results'],
                fn (ChatMessage $result) => $inWindow || $latest[$result->metadata['tool_name']] === $result->id,
            ));

            if ($results !== []) {
                $sent[$parentId] = ['parent' => $call['parent'], 'results' => $results];
            }
        }

        return $sent;
    }

    /**
     * The verbatim messages and the kept calls, back in the order they were written.
     *
     * By id and not appended at the end, because a result read out of its place in the
     * exchange is a result the model has to guess the moment of. Each call goes with its
     * results right behind it, which both providers require.
     *
     * @param \Illuminate\Support\Collection<int, ChatMessage> $verbatim
     * @param array<int, array{parent: ChatMessage, results: array<int, ChatMessage>}> $kept
     * @return array<int, array<string, mixed>>
     */
    protected function interleave(\Illuminate\Support\Collection $verbatim, array $kept): array
    {
        $entries = [];

        foreach ($verbatim as $message) {
            $entries[$message->id] = [['role' => $message->role, 'content' => $message->content]];
        }

        foreach ($kept as $parentId => $call) {
            $ids = array_map(fn (ChatMessage $result) => $result->metadata['tool_call_id'], $call['results']);

            // Only the calls being answered here. If the same turn also called a tool that does
            // not persist, its call goes too and OpenAI rejects a call with no result.
            $toolCalls = array_values(array_filter(
                $call['parent']->metadata['tool_calls'],
                fn ($toolCall) => in_array($toolCall['id'] ?? null, $ids, true),
            ));

            // Its prose only when it is going through verbatim anyway. Behind the window the
            // summary already has it, and saying it twice is saying it louder.
            $content = isset($entries[$parentId]) ? $call['parent']->content : null;

            $entries[$parentId] = [['role' => 'assistant', 'content' => $content ?: null, 'tool_calls' => $toolCalls]];

            foreach ($call['results'] as $result) {
                $entries[$parentId][] = [
                    'role' => 'tool',
                    'tool_call_id' => $result->metadata['tool_call_id'],
                    'content' => $result->content,
                ];
            }
        }

        ksort($entries);

        return array_merge(...array_values($entries) ?: [[]]);
    }

    /**
     * What a run of messages costs in the budget, tool calls included.
     *
     * @param array<int, array<string, mixed>> $entries
     * @return int
     */
    protected function tokensOf(array $entries): int
    {
        return array_sum(array_map(
            fn (array $entry) => $this->estimateTokens((string) ($entry['content'] ?? ''))
                + (isset($entry['tool_calls']) ? $this->estimateTokens(json_encode($entry['tool_calls'])) : 0),
            $entries,
        ));
    }

    /**
     * The names of the tools whose results stay in the history.
     *
     * Resolved once, from the registry given or the container's, so an app that registers
     * its tools normally gets this without wiring anything.
     *
     * @return array<int, string>
     */
    protected function persistentTools(): array
    {
        return $this->persistent ??= array_values(array_map(
            fn (Tool $tool) => $tool->name(),
            array_filter(
                ($this->tools ?? app(ToolRegistry::class))->all(),
                fn (Tool $tool) => $tool->persistsInHistory(),
            ),
        ));
    }

    /**
     * @param ChatSession $session
     * @param string $systemPrompt
     * @param int|null $keepFrom A message id. Everything from it on goes verbatim, however
     *                           long, as if it were among the recent turns: for an exchange
     *                           still running that a summary must not cut in half, such as
     *                           a reading in two parts with questions in between. Older
     *                           turns are summarised as usual. Null keeps only the recent
     *                           ones, as before.
     * @return array messages ready to send
     */
    public function buildHistory(ChatSession $session, string $systemPrompt, ?int $keepFrom = null): array
    {
        $maxHistoryTokens = (int) config('laragents.chat.max_history_tokens', 6000);
        $recentMin = (int) config('laragents.chat.recent_messages_min', 4);

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        // Only prose. The rest of the tool plumbing is deliberately excluded, see the class
        // docblock.
        $all = $session->messages()
            ->where(function ($query) {
                $query->where('role', 'user')
                    ->orWhere(function ($sub) {
                        $sub->where('role', 'assistant')->where('content', '!=', '');
                    });
            })
            ->orderBy('id')
            ->get();

        // And the calls to the tools that said their result is the subject rather than a
        // step. They go through SEPARATELY and never reach `compress()`: a summary written by
        // a model is exactly where a hand of cards loses a card, which is the failure this
        // whole thing exists to stop.
        $calls = $this->keptCalls($session);

        if ($all->isEmpty() && $calls === []) {
            return $messages;
        }

        $total = $all->count();
        $kept = $keepFrom === null ? 0 : $all->filter(fn ($m) => $m->id >= $keepFrom)->count();
        $recentCount = min(max($recentMin, $kept), $total);
        $recent = $all->slice($total - $recentCount)->values();
        $older = $all->slice(0, $total - $recentCount)->values();

        $summary = $session->compressed_summary ?? '';
        $compressedUntilId = $session->compressed_until_id;

        // Anything older that the current summary does not cover yet.
        $pending = $compressedUntilId
            ? $older->filter(fn ($m) => $m->id > $compressedUntilId)->values()
            : $older;

        $verbatim = $pending->concat($recent);
        $history = $this->interleave($verbatim, $this->keptToSend($calls, $verbatim->first()?->id));

        // The kept calls count, because they are sent like everything else. Leaving them out
        // would let a conversation carrying several large ones sail past the budget without
        // the budget noticing.
        $budget = $this->estimateTokens($summary) + $this->tokensOf($history);

        // With nothing pending there is nothing new to fold in, and compressing would only
        // re-summarise the summary: a paid call that cannot bring the budget down, because
        // what is over then is the recent turns or the kept calls, and neither is ever
        // compressed. Without this, a large kept result paid for that call on every turn.
        if ($budget <= $maxHistoryTokens || $pending->isEmpty()) {
            if ($summary !== '') {
                $messages[] = ['role' => 'system', 'content' => $this->summaryHeading() . $summary];
            }

            return array_merge($messages, $history);
        }

        $compressed = $this->compress($session, $summary, $pending->all());

        // No summary came back, so nothing moves. Marking the pending turns as summarised
        // would drop them from every later replay without them being in any summary: the
        // conversation would forget them for good. Sent as they are this once, over the
        // budget, and tried again next turn.
        if ($compressed === null) {
            if ($summary !== '') {
                $messages[] = ['role' => 'system', 'content' => $this->summaryHeading() . $summary];
            }

            return array_merge($messages, $history);
        }

        $summary = $compressed;

        $lastCompressedId = $pending->isNotEmpty() ? $pending->last()->id : $compressedUntilId;

        if ($lastCompressedId) {
            $session->updateSummary($summary, $lastCompressedId);
        }

        // Crossing the budget means a substantial amount has been said, which is exactly
        // when there is something worth remembering. This is the MAIN way memories get
        // written; the scheduled sweep only catches conversations that stop before ever
        // getting here.
        if (config('laragents.memory.distil_on_compress', true)) {
            DistilMemories::dispatch($session->getKey());
        }

        $messages[] = ['role' => 'system', 'content' => $this->summaryHeading() . $summary];

        // The window has moved up to the recent turns, so the kept calls behind it drop out
        // now, except the latest of each tool.
        return array_merge($messages, $this->interleave($recent, $this->keptToSend($calls, $recent->first()?->id)));
    }

    /**
     * Rough token count. Deliberately a heuristic and not a tokeniser: this decides
     * whether to compress, and being 10% out just means compressing a turn early or
     * late. Pulling in a real tokeniser to get that right is not worth the dependency.
     *
     * ~4 characters per token holds well enough for Latin scripts.
     */
    public function estimateTokens(string $text): int
    {
        return (int) ceil(mb_strlen($text) / 4);
    }

    /**
     * Summary heading.
     *
     * @return string
     */
    protected function summaryHeading(): string
    {
        return "Summary of the earlier conversation:\n";
    }

    /**
     * The new summary, or null when there is none to store.
     *
     * Null rather than an exception, and rather than the previous summary: the caller has to
     * know nothing was summarised, or it marks the pending turns as covered and they are
     * gone. A reply cut by the token cap or left empty counts as no summary too, because a
     * summary that stops halfway loses whatever it did not get to.
     *
     * @param ChatSession $session
     * @param string $currentSummary
     * @param array<int, mixed> $toCompress
     * @return string|null
     */
    protected function compress(ChatSession $session, string $currentSummary, array $toCompress): ?string
    {
        if (empty($toCompress) && $currentSummary === '') {
            return '';
        }

        $transcript = '';

        foreach ($toCompress as $message) {
            $role = is_array($message) ? ($message['role'] ?? 'user') : $message->role;
            $content = is_array($message) ? ($message['content'] ?? '') : $message->content;
            $label = $role === 'user' ? 'User' : 'Assistant';
            $transcript .= "{$label}: {$content}\n\n";
        }

        $previous = $currentSummary !== '' ? "Previous summary:\n{$currentSummary}\n\n" : '';

        $prompt = "Summarise the following conversation, preserving:\n"
            . "- Concrete facts mentioned (names, figures, dates, decisions)\n"
            . "- The current state of what the user needs\n"
            . "- Actions already taken and how they turned out\n\n"
            . $previous
            . "New messages to fold in:\n{$transcript}\n"
            . "Write a concise summary in " . ($this->language ?: config('laragents.chat.summary_language', 'English')) . ", 500 words at most.";

        $messages = [
            ['role' => 'system', 'content' => 'You summarise conversations precisely and concisely.'],
            ['role' => 'user', 'content' => $prompt],
        ];

        // Summarising is sending the conversation to a provider again, and the prompt
        // above asks the model to keep the names. Without this, a session the user marked
        // private is redacted turn by turn and then handed over whole the moment it grows
        // past its budget, which is a promise broken rather than a promise never made.
        $redactor = $this->redactorFor($session);
        $redactor?->beginTurn();

        try {
            $response = $this->client->chat(
                messages: $redactor ? $redactor->outbound($messages) : $messages,
                model: $this->summaryModel(),
                owner: $session->tenant,
                actor: $session->actor,
                operation: 'chat_compression',
                subject: $session,
            );

            if ($response->wasTruncated() || trim($response->content) === '') {
                Log::error('laragents: history compression returned no usable summary', [
                    'session_id' => $session->id,
                    'finish_reason' => $response->finishReason,
                ]);

                return null;
            }

            // Restored BEFORE it is returned, because the caller stores it. The mapping
            // is a first-seen counter that dies with this call, so a summary saved with
            // the markers still in it could never be read back: next turn's «AP_1» is a
            // different person, and there is nothing left to undo it with.
            return $redactor ? $redactor->inbound($response->content) : $response->content;
        } catch (\Throwable $e) {
            Log::error('laragents: history compression failed', [
                'session_id' => $session->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
