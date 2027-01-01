<?php

namespace App\Http\Controllers;

use App\Services\ChatbotSettings;
use App\Services\WatiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Admin-only chatbot tools: recent chat messages, and a one-off send test for
 * WATI session messages (text / reply buttons / list). Admin regardless of
 * role_page_access, like SystemMigrationController.
 */
class ChatbotAdminController extends Controller
{
    private function ensureAdmin(): void
    {
        if (optional(Auth::user())->role !== 'Admin') {
            abort(403, 'Only an Admin can use the chatbot tools.');
        }
    }

    public function index()
    {
        $this->ensureAdmin();

        return view('apps-chatbot-admin', [
            'messages' => DB::table('chat_messages')->orderByDesc('id')->limit(50)
                ->get(['id', 'mobile', 'direction', 'message_type', 'body', 'reply_id', 'created_at']),
            'result' => session('chatbot_result'),
            'mode' => ChatbotSettings::mode(),
            'testNumbers' => ChatbotSettings::get('test_numbers', ''),
            'blocked' => ChatbotSettings::blockedNumbers(),
            'aiEnabled' => ChatbotSettings::get('ai_enabled') === '1',
            'clinicInfo' => ChatbotSettings::get('clinic_info', ''),
            'waiting' => DB::table('chat_sessions')->where('handed_off', 1)->where('expires_at', '>', now())
                ->orderByDesc('last_activity_at')->get(['id', 'mobile', 'last_activity_at']),
        ]);
    }

    public function saveSettings(Request $request)
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'mode' => ['required', 'in:' . implode(',', ChatbotSettings::MODES)],
            'test_numbers' => ['nullable', 'string', 'max:500'],
        ]);

        ChatbotSettings::set('mode', $data['mode']);
        ChatbotSettings::set('test_numbers', $data['test_numbers'] ?? '');

        \Log::info('Chatbot settings changed', ['user_id' => Auth::id(), 'mode' => $data['mode']]);

        return back()->with('chatbot_result', 'Chatbot mode is now: ' . strtoupper($data['mode']));
    }

    public function saveAi(Request $request)
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'ai_enabled' => ['required', 'in:0,1'],
            'clinic_info' => ['nullable', 'string', 'max:10000'],
        ]);

        ChatbotSettings::set('ai_enabled', $data['ai_enabled']);
        ChatbotSettings::set('clinic_info', $data['clinic_info'] ?? '');

        \Log::info('Chatbot AI settings changed', ['user_id' => Auth::id(), 'ai_enabled' => $data['ai_enabled']]);

        return back()->with('chatbot_result', 'AI replies are now ' . ($data['ai_enabled'] === '1' ? 'ON' : 'OFF') . '. Clinic information saved.');
    }

    public function block(Request $request)
    {
        $this->ensureAdmin();

        $data = $request->validate(['mobile' => ['required', 'digits:10']]);

        ChatbotSettings::block($data['mobile']);
        \Log::info('Chatbot number blocked', ['user_id' => Auth::id(), 'mobile_tail' => substr($data['mobile'], -4)]);

        return back()->with('chatbot_result', "Blocked {$data['mobile']}. The bot will ignore this number.");
    }

    public function unblock(Request $request)
    {
        $this->ensureAdmin();

        $data = $request->validate(['mobile' => ['required', 'digits:10']]);

        ChatbotSettings::unblock($data['mobile']);

        return back()->with('chatbot_result', "Unblocked {$data['mobile']}.");
    }

    /** Staff finished with the chat: the bot answers this number again. */
    public function release(int $id)
    {
        $this->ensureAdmin();

        DB::table('chat_sessions')->where('id', $id)->update([
            'handed_off' => 0, 'state' => 'start', 'context' => json_encode([]), 'updated_at' => now(),
        ]);

        return back()->with('chatbot_result', 'Released - the bot will reply to this number again.');
    }

    public function sendTest(Request $request, WatiService $wati)
    {
        $this->ensureAdmin();

        $data = $request->validate([
            'mobile' => ['required', 'digits:10'],
            'kind' => ['required', 'in:text,buttons,list'],
        ]);

        $mobile = $data['mobile'];

        // Session messages only deliver inside WhatsApp's 24h window.
        $windowOpen = DB::table('chat_messages')
            ->where('mobile', $mobile)->where('direction', 'in')
            ->where('created_at', '>=', now()->subHours(24))->exists();

        if (!$windowOpen) {
            return back()->with('chatbot_result', "Not sent: no incoming message from {$mobile} in the last 24 hours (WhatsApp would reject it). Ask them to message the clinic number first.");
        }

        $label = '';
        switch ($data['kind']) {
            case 'buttons':
                $label = 'Chatbot test: buttons';
                $res = $wati->sendInteractiveButtons($mobile, 'Chatbot test - please tap a button.', ['Yes', 'No', 'Later']);
                break;
            case 'list':
                $label = 'Chatbot test: list';
                $res = $wati->sendInteractiveList($mobile, 'Chatbot test - please choose a specialisation.', 'Choose', [
                    ['title' => 'Cardiology', 'description' => 'Heart'],
                    ['title' => 'Orthopaedics', 'description' => 'Bones and joints'],
                    ['title' => 'Paediatrics'],
                ], 'Specialisations');
                break;
            default:
                $label = 'Chatbot test: text';
                $res = $wati->sendSessionText($mobile, 'Chatbot test message. No action needed.');
        }

        DB::table('chat_messages')->insert([
            'channel' => 'whatsapp',
            'mobile' => $mobile,
            'direction' => 'out',
            'message_type' => $data['kind'],
            'body' => $label,
            'payload' => json_encode($res['body'] ?? null),
            'created_at' => now(),
        ]);

        return back()->with('chatbot_result',
            ($res['ok'] ? 'WATI accepted the message.' : 'WATI reported a problem.')
            . "\n\n" . json_encode($res['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }
}
