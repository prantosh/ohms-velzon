<?php

namespace App\Support;

use App\Services\ChatbotFlowService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Chatbot sessions for the WhatsApp Message Report. A session is one
 * conversation from a number; it is reused while messages keep arriving
 * within the session lifetime (see ChatInboundMessageService) and is counted
 * on the day it started.
 */
class ChatbotSessionReport
{
    // Bot replies and the booking are written just after the patient's last
    // message, so a session's window runs a little past it.
    private const REPLY_GRACE_MINUTES = 2;

    /** One row per session started between the two dates (inclusive). */
    public static function sessions(string $fromDate, string $toDate): array
    {
        if (!Schema::hasTable('chat_sessions') || !Schema::hasTable('chat_messages')) {
            return [];
        }

        $sessions = DB::table('chat_sessions')
            ->where('channel', 'whatsapp')
            ->where('created_at', '>=', Carbon::parse($fromDate)->startOfDay())
            ->where('created_at', '<=', Carbon::parse($toDate)->endOfDay())
            ->orderBy('created_at')
            ->get();

        if ($sessions->isEmpty()) {
            return [];
        }

        $mobiles = $sessions->pluck('mobile')->unique()->values();
        $since = $sessions->first()->created_at;

        $inbound = DB::table('chat_messages')
            ->whereIn('chat_session_id', $sessions->pluck('id'))
            ->where('direction', 'in')
            ->groupBy('chat_session_id')
            ->selectRaw('chat_session_id, COUNT(*) as cnt, MIN(id) as first_id')
            ->get()
            ->keyBy('chat_session_id');

        // The WhatsApp profile name is only in the raw webhook payload.
        $firstPayloads = DB::table('chat_messages')
            ->whereIn('id', $inbound->pluck('first_id'))
            ->pluck('payload', 'chat_session_id');

        // Replies are not tagged with a session id: match on number and time.
        $replies = DB::table('chat_messages')
            ->whereIn('mobile', $mobiles)
            ->where('direction', 'out')
            ->where('created_at', '>=', $since)
            ->get(['mobile', 'created_at'])
            ->groupBy('mobile');

        $bookings = DB::table('doctor_appointments')
            ->whereIn('patient_mobile_no', $mobiles)
            ->where('remarks', ChatbotFlowService::BOT_REMARK)
            ->where('created_at', '>=', $since)
            ->get(['patient_mobile_no', 'patient_name', 'appointment_no', 'created_at'])
            ->groupBy('patient_mobile_no');

        return $sessions->map(function ($s) use ($inbound, $firstPayloads, $replies, $bookings) {
            $start = Carbon::parse($s->created_at);
            $last = Carbon::parse($s->last_activity_at ?? $s->created_at);
            $end = $last->copy()->addMinutes(self::REPLY_GRACE_MINUTES);
            $inWindow = fn ($row) => Carbon::parse($row->created_at)->between($start, $end);

            $replyCount = collect($replies->get($s->mobile))->filter($inWindow)->count();
            $booked = collect($bookings->get($s->mobile))->filter($inWindow);
            $payload = json_decode($firstPayloads[$s->id] ?? '', true);

            $status = match (true) {
                $booked->isNotEmpty() => 'Booked',
                (bool) $s->handed_off => 'Handed to Staff',
                $replyCount === 0 => 'No Bot Reply',
                $s->expires_at && Carbon::parse($s->expires_at)->isFuture() => 'In Progress',
                default => 'Ended Without Booking',
            };

            return [
                'log_date' => $start->toDateString(),
                'mobile' => $s->mobile,
                'name' => is_string($payload['senderName'] ?? null) ? $payload['senderName'] : null,
                'start_time' => $start->format('h:i A'),
                'last_time' => $last->format($last->isSameDay($start) ? 'h:i A' : 'd-m-Y h:i A'),
                'messages_in' => (int) ($inbound[$s->id]->cnt ?? 0),
                'replies' => $replyCount,
                'status' => $status,
                'appointments' => $booked->map(fn ($a) => $a->appointment_no . ' (' . $a->patient_name . ')')->implode(', '),
            ];
        })->all();
    }

    /** @return array{sessions: int, numbers: int, booked: int} */
    public static function totals($sessions): array
    {
        $sessions = collect($sessions);

        return [
            'sessions' => $sessions->count(),
            'numbers' => $sessions->pluck('mobile')->unique()->count(),
            'booked' => $sessions->where('status', 'Booked')->count(),
        ];
    }
}
