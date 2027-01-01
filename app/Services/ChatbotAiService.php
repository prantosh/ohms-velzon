<?php

namespace App\Services;

use Anthropic\Client;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Answers a patient's typed question with Claude, for the messages the menu
 * bot cannot handle. Only the question, the clinic information saved on
 * /system/chatbot, the public doctor timings and the test list rates are sent -- never a name,
 * mobile number or record. Every failure returns null, and the caller then
 * behaves as the bot did without AI.
 */
class ChatbotAiService
{
    private const MODEL = 'claude-haiku-5-5';
    private const MAX_PER_NUMBER_PER_DAY = 10;
    private const MAX_PER_DAY = 300;
    private const TIMEOUT_SECONDS = 12;   // the WhatsApp webhook is waiting
    private const MAX_ANSWER_CHARS = 900; // a WhatsApp button message holds 1024
    // item_code -> heading in the rate list; anything else is "Other services".
    private const RATE_GROUPS = [
        'PAT001' => 'Pathology (blood, urine etc.)', 'XRY001' => 'X-ray', 'USG001' => 'USG',
        'CRD001' => 'Heart and related tests', 'EMG001' => 'Nerve tests', 'END001' => 'Endoscopy',
        'EYE001' => 'Eye', 'DEN001' => 'Dental', 'DEM001' => 'Dental', 'VAC001' => 'Vaccination',
    ];

    public function __construct(private DoctorScheduleQueryService $schedule)
    {
    }

    /** For the live bot: respects the on/off switch and the daily limits. */
    public function answerFor(string $mobile, string $question): ?string
    {
        if (ChatbotSettings::get('ai_enabled') !== '1' || !$this->looksLikeQuestion($question)) {
            return null;
        }

        $day = now()->toDateString();

        foreach (["chatbot-ai:{$day}:{$mobile}" => self::MAX_PER_NUMBER_PER_DAY, "chatbot-ai:{$day}" => self::MAX_PER_DAY] as $key => $max) {
            Cache::add($key, 0, now()->endOfDay());

            if (Cache::increment($key) > $max) {
                return null;
            }
        }

        return $this->answer($question);
    }

    /** No switch or limits -- used directly by the chatbot:ask test command. */
    public function answer(string $question): ?string
    {
        $key = (string) config('services.anthropic.key');

        if ($key === '') {
            return null;
        }

        try {
            $client = new Client(apiKey: $key, requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => self::TIMEOUT_SECONDS]),
                'maxRetries' => 0,
            ]);

            $message = $client->messages->create(
                model: self::MODEL,
                maxTokens: 4000,
                outputConfig: ['effort' => 'low'],
                system: $this->instructions(),
                messages: [['role' => 'user', 'content' => mb_substr($question, 0, 500)]],
            );

            if ($message->stopReason !== 'end_turn') {
                return null;
            }

            $text = '';
            foreach ($message->content as $block) {
                if ($block->type === 'text') {
                    $text .= $block->text;
                }
            }
            $text = trim($text);

            return ($text === '' || str_contains($text, 'UNKNOWN')) ? null : mb_substr($text, 0, self::MAX_ANSWER_CHARS);
        } catch (\Throwable $e) {
            \Log::warning('Chatbot AI reply failed: ' . $e->getMessage());

            return null;
        }
    }

    /** Skips menu numbers, single letters and the like, which are not worth a call. */
    private function looksLikeQuestion(string $text): bool
    {
        return preg_match_all('/\p{L}/u', $text) >= 4;
    }

    private function instructions(): string
    {
        $info = trim((string) ChatbotSettings::get('clinic_info', ''));

        return "You answer WhatsApp messages from patients of Dr. Amitava Basu Smriti Swastha Raksha Kendra, a clinic in Nimta.\n"
            . "Answer only from the clinic information, doctor timings and rates below. Do not guess or add anything.\n"
            . "Reply in the language of the patient's message, in plain text, under 60 words.\n"
            . "Do not give medical advice, suggest medicines or interpret test results.\n"
            . "You cannot book, change or cancel anything; to book, the patient uses the \"Book appointment\" button.\n"
            . "Doctor timings are the usual weekly ones; actual open dates are shown while booking.\n"
            . "Rates are list prices in rupees; say the final amount is confirmed at the counter. If several tests could be meant, give up to 5 of them with their rates.\n"
            . "If the information below does not answer the message, reply with exactly: UNKNOWN\n\n"
            . 'Today is ' . now()->format('l, d M Y') . ".\n\n"
            . "<clinic_information>\n" . ($info !== '' ? $info : '(none saved)') . "\n</clinic_information>\n\n"
            . "<doctor_timings>\n" . $this->doctorTimings() . "\n</doctor_timings>\n\n"
            . "<rates>\n" . $this->rates() . "\n</rates>";
    }

    /** Active, priced items from the billing master. */
    private function rates(): string
    {
        return Cache::remember('chatbot-ai:rates', now()->addMinutes(10), function () {
            $groups = [];

            $items = DB::table('invoice_item_details')->where('status', 'Y')->where('rate', '>', 0)
                ->orderBy('item_description_sub')->get(['item_code', 'item_description_sub', 'rate']);

            foreach ($items as $item) {
                $group = self::RATE_GROUPS[$item->item_code] ?? 'Other services';
                $groups[$group][] = trim($item->item_description_sub) . ': ' . (float) $item->rate;
            }

            $out = [];
            foreach ($groups as $group => $lines) {
                $out[] = "[{$group}]\n" . implode("\n", $lines);
            }

            return implode("\n\n", $out);
        });
    }

    private function doctorTimings(): string
    {
        return Cache::remember('chatbot-ai:doctor-timings', now()->addMinutes(10), function () {
            $lines = [];

            foreach ($this->schedule->getScheduledSpecialisations() as $spec) {
                foreach ($this->schedule->getDoctorsBySpecialisation($spec->id) as $doctor) {
                    if ($this->schedule->getAvailableDays($doctor->id, true)->isEmpty()) {
                        continue;
                    }

                    $timing = preg_replace('/<br\s*\/?>/i', '; ', (string) $doctor->schedule_summary);
                    $lines[] = "{$spec->category}: {$doctor->doctor_name} - " . trim(html_entity_decode(strip_tags($timing)));
                }
            }

            return implode("\n", $lines);
        });
    }
}
