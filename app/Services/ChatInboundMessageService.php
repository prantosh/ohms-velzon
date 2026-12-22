<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Stores patient messages that arrive through the WATI "message" webhook
 * event and keeps the chat session for that number alive.
 *
 * Phase 1 only records; the booking conversation (replies) is added on top
 * of this in the flow service. Payload field names follow WATI's documented
 * webhook shape but are read defensively -- the raw JSON is always kept so
 * the real format can be checked from the first live messages.
 */
class ChatInboundMessageService
{
    public const SESSION_TTL_MINUTES = 30;

    /**
     * @return array{stored: bool, reason?: string, session_id?: int}
     */
    public function handle(array $payload): array
    {
        // owner=true means a message WE (or an agent / bot) sent, echoed back.
        if (filter_var($payload['owner'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return ['stored' => false, 'reason' => 'own message'];
        }

        $mobile = $this->nationalMobile((string) ($payload['waId'] ?? ''));

        if ($mobile === null) {
            return ['stored' => false, 'reason' => 'no valid number'];
        }

        [$type, $body, $replyId] = $this->extractContent($payload);

        $wamid = $this->str($payload['whatsappMessageId'] ?? $payload['id'] ?? null, 150);

        // WATI retries webhooks; the unique wamid makes a repeat a no-op.
        if ($wamid !== null && DB::table('chat_messages')->where('whatsapp_message_id', $wamid)->exists()) {
            return ['stored' => false, 'reason' => 'duplicate'];
        }

        // A brand-new contact can fire both 'message' and 'newContactMessageReceived'
        // for one WhatsApp message, possibly with different ids: the same text from
        // the same number within a few seconds is that one message, not a second one.
        if ($body !== null && DB::table('chat_messages')->where('mobile', $mobile)->where('direction', 'in')
            ->where('body', $body)->where('created_at', '>=', now()->subSeconds(5))->exists()) {
            return ['stored' => false, 'reason' => 'duplicate (same text within 5s)'];
        }

        $session = $this->touchSession($mobile);

        DB::table('chat_messages')->insert([
            'chat_session_id' => $session->id,
            'channel' => 'whatsapp',
            'mobile' => $mobile,
            'direction' => 'in',
            'message_type' => $type,
            'body' => $body,
            'reply_id' => $replyId,
            'whatsapp_message_id' => $wamid,
            'payload' => json_encode($payload),
            'created_at' => now(),
        ]);

        // Reply. A failure here must never fail the webhook (WATI would retry
        // an already-stored message), so it is logged and swallowed.
        try {
            app(ChatbotFlowService::class)->handle((int) $session->id, ['type' => $type, 'body' => $body, 'reply_id' => $replyId]);
        } catch (\Throwable $e) {
            \Log::error('Chatbot flow failed: ' . $e->getMessage(), ['session_id' => $session->id, 'file' => $e->getFile() . ':' . $e->getLine()]);
        }

        return ['stored' => true, 'session_id' => (int) $session->id];
    }

    /** Reuse the live session for this number, or start a fresh one. */
    private function touchSession(string $mobile): object
    {
        $session = DB::table('chat_sessions')
            ->where('channel', 'whatsapp')
            ->where('mobile', $mobile)
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();

        $expires = now()->addMinutes(self::SESSION_TTL_MINUTES);

        if ($session) {
            // A staff hand-off keeps its own (longer) expiry.
            DB::table('chat_sessions')->where('id', $session->id)->update(array_filter([
                'last_activity_at' => now(),
                'expires_at' => $session->handed_off ? null : $expires,
                'updated_at' => now(),
            ], fn ($v) => $v !== null));

            return $session;
        }

        $id = DB::table('chat_sessions')->insertGetId([
            'channel' => 'whatsapp',
            'mobile' => $mobile,
            'state' => 'start',
            'last_activity_at' => now(),
            'expires_at' => $expires,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('chat_sessions')->find($id);
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} type, text, reply id */
    private function extractContent(array $p): array
    {
        $list = $p['listReply'] ?? null;
        if (is_array($list) && $list) {
            return ['list_reply', $this->str($list['title'] ?? null, 1000), $this->str($list['id'] ?? $list['title'] ?? null, 100)];
        }

        // WATI sends reply-button taps as interactiveButtonReply; buttonReply
        // is the older/template quick-reply field. Take whichever is filled.
        $button = (is_array($p['interactiveButtonReply'] ?? null) && $p['interactiveButtonReply'])
            ? $p['interactiveButtonReply']
            : ($p['buttonReply'] ?? null);
        if (is_array($button) && $button) {
            return ['button_reply', $this->str($button['text'] ?? $button['title'] ?? null, 1000), $this->str($button['id'] ?? $button['text'] ?? $button['title'] ?? null, 100)];
        }

        return [$this->str($p['type'] ?? null, 30) ?? 'text', $this->str($p['text'] ?? null, 4000), null];
    }

    /** 91XXXXXXXXXX / 0XXXXXXXXXX / XXXXXXXXXX -> XXXXXXXXXX, else null. */
    private function nationalMobile(string $waId): ?string
    {
        $digits = preg_replace('/\D/', '', $waId);

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }

        return strlen($digits) === 10 ? $digits : null;
    }

    private function str(mixed $v, int $max): ?string
    {
        return is_scalar($v) && (string) $v !== '' ? mb_substr((string) $v, 0, $max) : null;
    }
}
