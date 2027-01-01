<?php

namespace App\Services;

use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Specialisation;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menu-driven WhatsApp booking conversation (English). Claude only answers
 * questions the menu cannot (ChatbotAiService); booking itself uses no AI.
 *
 * Every step stores the options it last offered in the session context;
 * a patient's reply is matched against THOSE (by label -- WATI's own
 * reply ids are positional), so a stale tap on an older message can never
 * select the wrong doctor/slot. Bookings go through AppointmentBookingService
 * exactly like the public web page, minus the OTP: a WhatsApp sender's
 * number is already verified.
 *
 * States: start, spec, doctor, date, period, slot, patient, name, age,
 * gender, confirm.
 */
class ChatbotFlowService
{
    private const LIST_PAGE = 8;      // rows per list page (+ "More" + "Home" rows = WATI max 10)
    private const HOME = ['key' => '__home', 'label' => 'Home'];
    private const DATE_WINDOW_DAYS = 14;
    private const MAX_SLOTS_UNGROUPED = 10;
    // A number with more patients than this is never listed -- the sender types a name instead.
    private const SEARCH_MAX_SHOWN = 8;
    // Shown to anyone whose first message isn't a booking word.
    private const ASSIST_PHONE = '9051132429';

    // Misuse limits, per mobile number. Only bookings made by the bot count.
    private const MAX_UPCOMING_BOOKINGS = 6;
    private const MAX_BOOKINGS_PER_DAY = 3;
    private const MAX_MESSAGES = 40;          // inbound messages ...
    private const MESSAGE_WINDOW_MINUTES = 10; // ... within this many minutes
    public const BOT_REMARK = 'Booked via WhatsApp chatbot';

    public function __construct(
        private WatiService $wati,
        private DoctorScheduleQueryService $schedule,
        private AppointmentBookingService $booking,
        private ChatbotAiService $ai
    ) {
    }

    /** @param array{type: ?string, body: ?string, reply_id: ?string} $in */
    public function handle(int $sessionId, array $in): void
    {
        $session = DB::table('chat_sessions')->find($sessionId);

        if (!$session || $session->handed_off || ChatbotSettings::isBlocked($session->mobile) || !ChatbotSettings::allowedFor($session->mobile)) {
            return;
        }

        $mobile = $session->mobile;

        // Flood / bot-to-bot loop guard: past the limit, stay silent (messages are still stored).
        $recent = DB::table('chat_messages')->where('mobile', $mobile)->where('direction', 'in')
            ->where('created_at', '>=', now()->subMinutes(self::MESSAGE_WINDOW_MINUTES))->count();

        if ($recent > self::MAX_MESSAGES) {
            if ($recent === self::MAX_MESSAGES + 1) {
                \Log::warning('Chatbot rate limit hit', ['mobile_tail' => substr($mobile, -4), 'messages' => $recent]);
            }

            return;
        }

        $ctx = json_decode($session->context ?? '', true) ?: [];
        $state = $session->state ?: 'start';
        $text = trim((string) ($in['body'] ?? ''));
        $word = mb_strtolower($text);
        $isTyped = ($in['type'] ?? 'text') === 'text';

        // Voice notes, photos, stickers... -- nothing we can read.
        if ($text === '' && !in_array($in['type'] ?? '', ['list_reply', 'button_reply'], true)) {
            if ($state === 'start' && empty($ctx['offered'])) {
                $this->prompt($session->id, $mobile, 'fallback', []);

                return;
            }

            $this->say($mobile, 'Sorry, I can only read text and menu choices. Please use the options I send, or type MENU to start again.');
            $this->prompt($session->id, $mobile, $state, $ctx);

            return;
        }

        // HOME (button, list row or typed) goes back to the starting menu from any step.
        if ($word === 'home' && !($state === 'start' || $state === 'fallback')) {
            $this->prompt($session->id, $mobile, 'start', []);

            return;
        }

        // Global commands (typed only, so a button/list label can't trigger them).
        if ($isTyped) {
            if (in_array($word, ['hi', 'hii', 'hello', 'hey', 'menu', 'start', 'restart', 'namaste', 'hlo', 'book', 'booking', 'appointment'], true)) {
                $this->prompt($session->id, $mobile, 'start', []);

                return;
            }
            if (in_array($word, ['cancel', 'stop', 'exit', 'quit'], true)) {
                $this->say($mobile, 'Okay, I have cancelled this. Type MENU any time to start again.');
                $this->save($session->id, 'start', []);

                return;
            }
            if (in_array($word, ['staff', 'agent', 'human', 'help', 'support'], true)) {
                $this->handOff($session->id, $mobile);

                return;
            }
        }

        // A fresh conversation that did not open with a booking word (those
        // were handled above): don't guess -- offer booking or a phone number.
        if ($state === 'start' && empty($ctx['offered'])) {
            $answer = $isTyped ? $this->ai->answerFor($mobile, $text) : null;
            $this->prompt($session->id, $mobile, 'fallback', $answer ? ['answer' => $answer] : []);

            return;
        }

        // Free-text steps.
        if ($state === 'name') {
            if (!preg_match("/^[\p{L}][\p{L} .'\-]{1,58}$/u", $text)) {
                $this->say($mobile, "That doesn't look like a name. Please type the patient's full name, letters only.");

                return;
            }
            $ctx['patient'] = ['id' => null, 'name' => preg_replace('/\s+/', ' ', $text)];
            $this->prompt($session->id, $mobile, 'age', $ctx);

            return;
        }

        if ($state === 'patient_search') {
            $q = $this->norm($text);

            if ($q === 'new') {
                $this->prompt($session->id, $mobile, 'name', $this->clearFrom($ctx, ['all', 'page', 'offered']));

                return;
            }

            if (mb_strlen($q) < 3) {
                $this->say($mobile, "Please type at least 3 letters of the patient's name, or type NEW for a new patient.");

                return;
            }

            $matches = $this->patientsOnNumber($mobile)->filter(fn ($p) => $this->nameMatches((string) $p->patient_name, $q))->values();

            if ($matches->isEmpty()) {
                $this->say($mobile, "I couldn't find that name on this number. Check the spelling and try again, or type NEW for a new patient.");

                return;
            }

            if ($matches->count() > self::SEARCH_MAX_SHOWN) {
                $this->say($mobile, 'Several patients match that. Please type more of the full name.');

                return;
            }

            $ctx = $this->clearFrom($ctx, ['page', 'offered']);
            $ctx['all'] = array_merge([['key' => '__new', 'label' => 'New patient']], $matches->map(fn ($p) => $this->patientRow($p))->all());
            $this->prompt($session->id, $mobile, 'patient', $ctx);

            return;
        }

        if ($state === 'age') {
            $age = $this->parseAge($text);
            if (!$age) {
                $this->say($mobile, "Sorry, I could not understand the age. Please type it like this:\n\n• 1 year or older: only the number, for example 34\n• Baby below 1 year: number and the word months, for example 6 months");

                return;
            }
            $ctx['patient']['age'] = $age['years'];
            $ctx['patient']['months'] = $age['months'];
            // A saved patient who only lacked an age already has a gender on file.
            $this->prompt($session->id, $mobile, !empty($ctx['patient']['gender']) ? 'confirm' : 'gender', $ctx);

            return;
        }

        // Choice steps.
        $choice = $this->pick($ctx, $in);

        if (!$choice) {
            // Not at the patient-choosing steps: what is typed there is usually a name.
            $answer = $isTyped && !in_array($state, ['patient', 'similar'], true)
                ? $this->ai->answerFor($mobile, $text) : null;

            if ($answer && in_array($state, ['start', 'fallback'], true)) {
                $this->prompt($session->id, $mobile, 'fallback', ['answer' => $answer]);

                return;
            }
            if ($answer) {
                $this->say($mobile, $answer);
                $this->prompt($session->id, $mobile, $state, $ctx);

                return;
            }

            $this->say($mobile, "Sorry, I didn't understand that. Please choose one of the options below.");
            $this->prompt($session->id, $mobile, $state, $ctx);

            return;
        }

        if ($choice['key'] === '__home') {
            $this->prompt($session->id, $mobile, 'start', []);

            return;
        }

        if ($choice['key'] === '__more') {
            $ctx['page'] = ($ctx['page'] ?? 0) + 1;
            $this->prompt($session->id, $mobile, $state, $ctx);

            return;
        }

        $key = $choice['key'];

        switch ($state) {
            case 'fallback':
            case 'start':
                if ($this->bookingLimitReached($mobile)) {
                    $this->say($mobile, $this->limitMessage());
                    $this->save($session->id, 'start', []);
                    break;
                }
                $this->prompt($session->id, $mobile, 'spec', []);
                break;

            case 'spec':
                $this->prompt($session->id, $mobile, 'doctor', ['spec_id' => (int) $key, 'spec_name' => $choice['label']]);
                break;

            case 'doctor':
                $doctor = Doctor::find((int) $key);
                $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered', 'date', 'slot', 'period']);
                $ctx['doctor_id'] = (int) $key;
                $ctx['doctor_name'] = $doctor->doctor_name ?? $choice['label'];
                $this->prompt($session->id, $mobile, 'date', $ctx);
                break;

            case 'date':
                $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered', 'slot', 'period']);
                $ctx['date'] = $key;
                $this->prompt($session->id, $mobile, 'slot', $ctx);
                break;

            case 'period':
                $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered']);
                $ctx['period'] = $key;
                $this->prompt($session->id, $mobile, 'slot', $ctx);
                break;

            case 'slot':
                [$sessionRowId, $value] = explode('|', $key, 2);
                $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered']);
                $ctx['slot'] = ['session_id' => (int) $sessionRowId, 'value' => $value, 'label' => $choice['label']];
                if ($this->timeIsOver($ctx['date'], $value)) {
                    $this->regret($session->id, $mobile, $ctx);
                    break;
                }
                $this->prompt($session->id, $mobile, 'patient', $ctx);
                break;

            case 'patient':
                $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered']);
                if ($key === '__new') {
                    $this->prompt($session->id, $mobile, 'name', $ctx);
                    break;
                }
                $p = $this->patientsOnNumber($mobile)->firstWhere('id', (int) $key);
                if (!$p) {
                    $this->prompt($session->id, $mobile, 'patient', $ctx);
                    break;
                }
                $ctx['patient'] = [
                    'id' => $p->id, 'name' => $p->patient_name,
                    'age' => $p->age, 'months' => $p->age_months, 'gender' => $p->gender,
                ];
                $this->prompt($session->id, $mobile, ($p->age === null && $p->age_months === null) ? 'age' : 'confirm', $ctx);
                break;

            case 'similar':
                $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered']);
                if ($key === '__new') {
                    $ctx['confirm_new'] = true;
                    $this->book($session->id, $mobile, $ctx);
                    break;
                }
                $p = $this->patientsOnNumber($mobile)->firstWhere('id', (int) $key);
                if (!$p) {
                    $this->prompt($session->id, $mobile, 'start', []);
                    break;
                }
                $ctx['patient'] = ['id' => $p->id, 'name' => $p->patient_name, 'age' => $p->age, 'months' => $p->age_months, 'gender' => $p->gender];
                $this->prompt($session->id, $mobile, ($p->age === null && $p->age_months === null) ? 'age' : 'confirm', $ctx);
                break;

            case 'gender':
                $ctx['patient']['gender'] = $choice['label'];
                $this->prompt($session->id, $mobile, 'confirm', $ctx);
                break;

            case 'confirm':
                if ($key === 'yes') {
                    $this->book($session->id, $mobile, $ctx);
                } else {
                    $this->prompt($session->id, $mobile, 'start', []);
                }
                break;
        }
    }

    /* ------------------------------------------------------------------ */
    /*  Steps                                                              */
    /* ------------------------------------------------------------------ */

    private function clearFrom(array $ctx, array $keys): array
    {
        foreach ($keys as $k) {
            unset($ctx[$k]);
        }

        return $ctx;
    }

    /** Sends the question for $state and persists state + context. */
    private function prompt(int $sessionId, string $mobile, string $state, array $ctx): void
    {
        switch ($state) {
            case 'start':
                $ctx = ['offered' => $this->offer([['key' => 'book', 'label' => 'Book appointment']], 20)];
                $this->buttons($mobile, "Welcome to Dr. Amitava Basu Smriti Swastha Raksha Kendra, Nimta\n\nHello! I can help you book a doctor appointment.\n\nTap the button below to begin.", $ctx['offered']);
                break;

            case 'fallback':
                $body = $ctx['answer'] ?? 'Please call ' . self::ASSIST_PHONE . " for any assistance.\n\nTo book a doctor appointment, tap the button below.";
                $ctx = ['offered' => $this->offer([['key' => 'book', 'label' => 'Book appointment']], 20)];
                $this->buttons($mobile, $body, $ctx['offered']);
                break;

            case 'spec':
                if (!isset($ctx['all'])) {
                    $ctx['all'] = $this->schedule->getScheduledSpecialisations()
                        ->map(fn (Specialisation $s) => ['key' => (string) $s->id, 'label' => (string) $s->category])->values()->all();
                }
                if (!$ctx['all']) {
                    $this->say($mobile, 'Sorry, no doctors are open for booking on WhatsApp right now. Please call the clinic.');
                    $state = 'start';
                    $ctx = [];
                    break;
                }
                $this->numbered($mobile, 'Which department do you need?', $ctx);
                break;

            case 'doctor':
                if (!isset($ctx['all'])) {
                    $ctx['all'] = $this->schedule->getDoctorsBySpecialisation($ctx['spec_id'])
                        ->filter(fn ($d) => $this->schedule->getAvailableDays($d->id, true)->isNotEmpty())
                        ->map(fn ($d) => [
                            'key' => (string) $d->id,
                            'label' => $d->doctor_name,
                            'desc' => $this->plain($d->schedule_summary),
                        ])->values()->all();
                }
                if (!$ctx['all']) {
                    $this->say($mobile, "Sorry, no {$ctx['spec_name']} doctor is open for booking right now. Please choose another department.");
                    $this->prompt($sessionId, $mobile, 'spec', []);

                    return;
                }
                $this->list($mobile, $ctx, "{$ctx['spec_name']} - choose a doctor:", 'Choose doctor', 'Doctors');
                break;

            case 'date':
                if (!isset($ctx['all'])) {
                    $ctx['all'] = $this->upcomingDates($ctx['doctor_id']);
                }
                if (!$ctx['all']) {
                    $this->say($mobile, "Sorry, {$ctx['doctor_name']} has no open slots in the next " . self::DATE_WINDOW_DAYS . ' days. Please choose another doctor.');
                    $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered']);
                    $this->prompt($sessionId, $mobile, 'doctor', $ctx);

                    return;
                }
                $note = $this->todayIsOver($ctx['doctor_id'])
                    ? "Sorry, we cannot book for today as the doctor's schedule time is over.\n\n" : '';
                $this->list($mobile, $ctx, "{$note}{$ctx['doctor_name']}\nWhich date would you like?", 'Choose date', 'Available dates');
                break;

            case 'period':
            case 'slot':
                $slots = $this->slotsFor($ctx['doctor_id'], $ctx['date']);

                if (!$slots) {
                    if ($ctx['date'] < Carbon::today()->toDateString()
                        || ($ctx['date'] === Carbon::today()->toDateString() && $this->todayIsOver($ctx['doctor_id']))) {
                        $this->regret($sessionId, $mobile, $ctx);

                        return;
                    }
                    $this->say($mobile, 'Sorry, that date has just filled up. Please choose another date.');
                    $ctx = $this->clearFrom($ctx, ['date', 'all', 'page', 'offered', 'period']);
                    $this->prompt($sessionId, $mobile, 'date', $ctx);

                    return;
                }

                if (empty($ctx['period']) && count($slots) > self::MAX_SLOTS_UNGROUPED) {
                    $periods = [];
                    foreach ($slots as $s) {
                        $periods[$this->periodOf($s['value'])] = true;
                    }
                    if (count($periods) > 1) {
                        $state = 'period';
                        $this->choices($mobile, 'Which time of day suits you?', array_map(fn ($p) => ['key' => $p, 'label' => ucfirst($p)], array_keys($periods)), $ctx);
                        break;
                    }
                }

                $state = 'slot';
                if (!isset($ctx['all'])) {
                    $period = $ctx['period'] ?? null;
                    $ctx['all'] = array_values(array_map(fn ($s) => [
                        'key' => $s['session_id'] . '|' . $s['value'],
                        'label' => Carbon::parse($s['value'])->format('h:i A'),
                        'desc' => $s['remaining'] . ' left',
                    ], array_filter($slots, fn ($s) => !$period || $this->periodOf($s['value']) === $period)));
                }
                $this->list($mobile, $ctx, 'Choose a time on ' . Carbon::parse($ctx['date'])->format('D, d M Y') . ':', 'Choose time', 'Available times');
                break;

            case 'patient':
                if (!isset($ctx['all'])) {
                    $existing = $this->patientsOnNumber($mobile);
                    if ($existing->isEmpty()) {
                        $this->prompt($sessionId, $mobile, 'name', $ctx);

                        return;
                    }
                    // Busy (e.g. reception / agent) numbers: don't list strangers' names.
                    if ($existing->count() > self::SEARCH_MAX_SHOWN) {
                        $ctx = $this->clearFrom($ctx, ['all', 'page', 'offered']);
                        $this->ask($mobile, "Several patients are saved on this number.\n\nPlease type the patient's name (first name is enough), or type NEW for a new patient.", $ctx);
                        $state = 'patient_search';
                        break;
                    }
                    $ctx['all'] = array_merge(
                        [['key' => '__new', 'label' => 'New patient']],
                        $existing->map(fn ($p) => $this->patientRow($p))->all()
                    );
                }
                $this->list($mobile, $ctx, 'Name of Patient', 'Choose patient', 'Patients');
                break;

            case 'similar':
                $this->list($mobile, $ctx, "A patient with a very similar name is already saved on this number.\n\nIs the appointment for one of them?", 'Choose patient', 'Patients');
                break;

            case 'name':
                // Plain text: a button here reads as "tap to enter the name", and
                // the only one we could offer (Home) throws the booking away.
                $this->say($mobile, "Name of Patient:\nType the full name in the message box below and send it.");
                break;

            case 'age':
                $this->ask($mobile, "What is the age of {$ctx['patient']['name']}?\n\n• 1 year or older: type only the number, for example 34\n• Baby below 1 year: type the months, for example 6 months", $ctx);
                break;

            case 'gender':
                $this->choices($mobile, 'Gender of the patient?', [['key' => 'm', 'label' => 'Male'], ['key' => 'f', 'label' => 'Female'], ['key' => 'o', 'label' => 'Other']], $ctx);
                break;

            case 'confirm':
                $p = $ctx['patient'];
                $ageText = ($p['age'] ?? null) !== null || ($p['months'] ?? null) !== null
                    ? \App\Support\PatientAge::format($p['age'] ?? 0, $p['months'] ?? 0) : null;
                $this->choices($mobile,
                    "Please confirm your appointment:\n\n"
                    . "Doctor: {$ctx['doctor_name']}\n"
                    . 'Date: ' . Carbon::parse($ctx['date'])->format('D, d M Y') . "\n"
                    . "Time: {$ctx['slot']['label']}\n"
                    . 'Patient: ' . $this->displayName($p['name'])
                    . ($ageText ? "\nAge: {$ageText}" : '')
                    . (!empty($p['gender']) ? "\nGender: " . ucfirst(mb_strtolower($p['gender'])) : ''),
                    [['key' => 'yes', 'label' => 'Confirm']],
                    $ctx);
                break;
        }

        $this->save($sessionId, $state, $ctx);
    }

    private function book(int $sessionId, string $mobile, array $ctx): void
    {
        // Re-checked here: the limit could have been reached while this chat was open.
        if ($this->bookingLimitReached($mobile)) {
            $this->say($mobile, $this->limitMessage());
            $this->save($sessionId, 'start', []);

            return;
        }

        // The chat may have been left open until after the chosen time.
        if ($this->timeIsOver($ctx['date'], $ctx['slot']['value'])) {
            $this->regret($sessionId, $mobile, $ctx);

            return;
        }

        $p = $ctx['patient'];

        // "New patient" typed with a name already on this number is that
        // patient: book under the saved record and leave its age/gender
        // alone (book() would otherwise overwrite them with what was typed).
        if (empty($p['id'])) {
            $same = $this->patientsOnNumber($mobile)->first(fn ($x) => $this->norm((string) $x->patient_name) === $this->norm($p['name']));
            if ($same) {
                // Keep what is on file, but a saved record with no age/gender takes what was just typed.
                $hasAge = $same->age !== null || $same->age_months !== null;
                $p = [
                    'id' => $same->id, 'name' => $same->patient_name,
                    'age' => $hasAge ? $same->age : ($p['age'] ?? null),
                    'months' => $hasAge ? $same->age_months : ($p['months'] ?? null),
                    'gender' => $same->gender ?: ($p['gender'] ?? null),
                ];
                $ctx['patient'] = $p;
            }
        }

        $result = $this->booking->book([
            'doctor_id' => $ctx['doctor_id'],
            'doctor_schedule_session_id' => $ctx['slot']['session_id'],
            'patient_id' => $p['id'] ?? null,
            'patient_name' => $p['name'],
            'patient_mobile_no' => $mobile,
            'patient_age' => isset($p['age']) ? (string) $p['age'] : '',
            'patient_age_months' => isset($p['months']) ? (string) $p['months'] : '',
            'patient_gender' => $p['gender'] ?? '',
            'appointment_date' => $ctx['date'],
            'appointment_time' => $ctx['slot']['value'],
            'remarks' => self::BOT_REMARK,
            'created_by' => null,
            // A near-miss of a name already on this number is usually the same
            // person typed differently -- ask instead of creating a duplicate.
            'check_similar_patient' => empty($p['id']),
            'confirm_new_patient' => !empty($ctx['confirm_new']),
        ]);

        if (($result['status'] ?? null) === 'similar_patient') {
            $ctx = $this->clearFrom($ctx, ['page', 'offered']);
            $ctx['all'] = array_merge(
                array_map(fn ($x) => $this->patientRow($x), $result['patients']),
                [['key' => '__new', 'label' => 'No, new patient']]
            );
            $this->prompt($sessionId, $mobile, 'similar', $ctx);

            return;
        }

        if (($result['status'] ?? false) === true && !empty($result['appointment'])) {
            // The booking service's confirmation template already tells the
            // patient; only speak if that did not go out (auto-send off, send
            // failed, or an existing booking was moved to another time).
            if (empty($result['confirmation_sent'])) {
                $a = $result['appointment'];
                $this->say($mobile,
                    "Your appointment is booked.\n\n"
                    . "Appointment no: {$a->appointment_no}\n"
                    . (isset($a->token_no) ? "Token no: {$a->token_no}\n" : '')
                    . "Doctor: {$ctx['doctor_name']}\n"
                    . 'Date: ' . Carbon::parse($ctx['date'])->format('D, d M Y') . "\n"
                    . "Time: {$ctx['slot']['label']}\n"
                    . 'Patient: ' . $this->displayName($p['name']) . "\n\n"
                    . 'Please arrive a little early. Type MENU to book another appointment.');
            }
            $this->save($sessionId, 'start', []);

            return;
        }

        // Slot taken / blackout etc.: say why and show fresh times.
        $this->say($mobile, ($result['message'] ?? 'Sorry, I could not book that.') . ' Let me show you the available times again.');
        $ctx = $this->clearFrom($ctx, ['slot', 'all', 'period', 'page', 'offered']);
        $this->prompt($sessionId, $mobile, 'slot', $ctx);
    }

    private function handOff(int $sessionId, string $mobile): void
    {
        DB::table('chat_sessions')->where('id', $sessionId)->update([
            'handed_off' => 1,
            'state' => 'start',
            'context' => json_encode([]),
            'expires_at' => now()->addHours(12),
            'updated_at' => now(),
        ]);

        $this->say($mobile, 'Okay. A member of our staff will reply to you here. Please wait.');
    }

    /* ------------------------------------------------------------------ */
    /*  Data helpers                                                       */
    /* ------------------------------------------------------------------ */

    /** Next N days on which the doctor has at least one bookable slot. */
    private function upcomingDates(int $doctorId): array
    {
        $days = $this->schedule->getAvailableDays($doctorId, true)->map(fn ($d) => strtolower($d))->all();
        $out = [];

        for ($i = 0; $i < self::DATE_WINDOW_DAYS; $i++) {
            $date = Carbon::today()->addDays($i);

            if (!in_array(strtolower($date->format('l')), $days, true)) {
                continue;
            }

            $n = count($this->slotsFor($doctorId, $date->toDateString()));

            if ($n > 0) {
                $out[] = ['key' => $date->toDateString(), 'label' => $date->format('D, d M'), 'desc' => $n . ($n === 1 ? ' slot' : ' slots')];
            }
        }

        return $out;
    }

    private function timeIsOver(string $date, string $time): bool
    {
        return Carbon::parse($date . ' ' . $time)->lte(now());
    }

    /** Today still has unfilled slots on the schedule, but all their times have passed. */
    private function todayIsOver(int $doctorId): bool
    {
        $today = Carbon::today()->toDateString();

        return !$this->slotsFor($doctorId, $today)
            && (bool) $this->schedule->getAvailableSlots($doctorId, $today, true);
    }

    /** Apologises for a date/time that has passed and offers the current dates. */
    private function regret(int $sessionId, string $mobile, array $ctx): void
    {
        $when = Carbon::parse($ctx['date'])->format('D, d M Y')
            . (isset($ctx['slot']['label']) ? " at {$ctx['slot']['label']}" : '');

        $this->say($mobile, "We are sorry, the schedule time of {$ctx['doctor_name']} on {$when} is already over, so we cannot book this appointment. Please choose another date.");
        $this->prompt($sessionId, $mobile, 'date', $this->clearFrom($ctx, ['date', 'slot', 'period', 'all', 'page', 'offered']));
    }

    /** Open slots for a date; slots already in the past are dropped. */
    private function slotsFor(int $doctorId, string $date): array
    {
        $slots = $this->schedule->getAvailableSlots($doctorId, $date, true);

        return array_values(array_filter($slots, fn ($s) => !$this->timeIsOver($date, $s['value'])));
    }

    /** Too many live future bookings, or too many made today, by the bot on this number. */
    private function bookingLimitReached(string $mobile): bool
    {
        $bot = fn () => DB::table('doctor_appointments')->where('patient_mobile_no', $mobile)->where('remarks', self::BOT_REMARK);

        $upcoming = $bot()->where('appointment_status', 'Booked')->where('appointment_date', '>=', now()->toDateString())->count();

        if ($upcoming >= self::MAX_UPCOMING_BOOKINGS) {
            return true;
        }

        return $bot()->where('created_at', '>=', now()->startOfDay())->count() >= self::MAX_BOOKINGS_PER_DAY;
    }

    private function limitMessage(): string
    {
        return 'Sorry, this number has reached the limit for online bookings. Please call ' . self::ASSIST_PHONE . ' to book an appointment.';
    }

    /** Active patients saved on this number, as primary or as an extra linked number. */
    private function patientsOnNumber(string $mobile)
    {
        $codes = DB::table('patient_mobile_numbers')->where('mobile_no', $mobile)->pluck('patient_id');

        return Patient::where('status', 'A')
            ->where(fn ($q) => $q->where('mobile_no', $mobile)->orWhereIn('patient_id', $codes))
            ->orderBy('patient_name')
            ->get(['id', 'patient_id', 'patient_name', 'age', 'age_months', 'gender']);
    }

    private function patientRow($p): array
    {
        return [
            'key' => (string) $p->id,
            'label' => (string) $p->patient_name,
            'desc' => trim(($p->age !== null ? $p->age . ' yrs' : '') . ($p->gender ? ', ' . $p->gender : ''), ', '),
        ];
    }

    private function norm(?string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $s)));
    }

    /** Typed text is inside the name, or a close spelling of the whole name / one of its words. */
    private function nameMatches(string $name, string $q): bool
    {
        $n = $this->norm($name);

        if (str_contains($n, $q)) {
            return true;
        }

        if (strlen($q) >= 4) {
            foreach (explode(' ', $n) as $w) {
                if (levenshtein($w, $q) <= 1) {
                    return true;
                }
            }

            return levenshtein($n, $q) <= 2;
        }

        return false;
    }

    private function periodOf(string $time): string
    {
        $h = (int) substr($time, 0, 2);

        return $h < 12 ? 'morning' : ($h < 17 ? 'afternoon' : 'evening');
    }

    /** "7", "34", "6m", "6 months" -> years/months, else null. */
    private function parseAge(string $text): ?array
    {
        $t = mb_strtolower(trim($text));

        if (preg_match('/^(\d{1,3})(\s*(y|yr|yrs|year|years))?$/', $t, $m) && (int) $m[1] <= 150) {
            return ['years' => (int) $m[1], 'months' => 0];
        }

        if (preg_match('/^(\d{1,2})\s*(m|mo|month|months)$/', $t, $m) && (int) $m[1] <= 11) {
            return ['years' => 0, 'months' => (int) $m[1]];
        }

        return null;
    }

    /** "swapan das" -> "Swapan Das", for messages only; other letters are left as typed. */
    private function displayName(string $name): string
    {
        return preg_replace_callback('/(^|[\s.])(\p{Ll})/u', fn ($m) => $m[1] . mb_strtoupper($m[2]), $name);
    }

    private function plain(?string $html): string
    {
        $t = preg_replace('/<br\s*\/?>/i', ' ', (string) $html);

        return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($t))));
    }

    /* ------------------------------------------------------------------ */
    /*  Matching / sending                                                 */
    /* ------------------------------------------------------------------ */

    /** Truncate labels to what WhatsApp will actually show, so replies match. */
    private function offer(array $options, int $max): array
    {
        return array_map(fn ($o) => ['key' => $o['key'], 'label' => mb_substr($o['label'], 0, $max)], $options);
    }

    private function pick(array $ctx, array $in): ?array
    {
        $offered = $ctx['offered'] ?? [];
        $norm = fn ($s) => $this->norm($s);
        $text = $norm($in['body'] ?? '');

        if (!$offered || $text === '') {
            return null;
        }

        // A numbered text list: "5", "5." or "5)" picks the fifth line.
        if (!empty($ctx['numbered']) && preg_match('/^(\d{1,3})\s*[.)]?$/', $text, $m)) {
            return $offered[(int) $m[1] - 1] ?? null;
        }

        $hits = array_keys(array_filter($offered, fn ($o) => $norm($o['label']) === $text));

        if (count($hits) === 1) {
            return $offered[$hits[0]];
        }

        // Two options with the same visible label: WATI's list index (0-<row>) breaks the tie.
        if (count($hits) > 1 && preg_match('/^\d+-(\d+)$/', (string) ($in['reply_id'] ?? ''), $m) && in_array((int) $m[1], $hits, true)) {
            return $offered[(int) $m[1]];
        }

        return null;
    }

    /** Sends one page of a list and records what was offered. */
    private function list(string $mobile, array &$ctx, string $body, string $buttonText, string $section): void
    {
        $all = $ctx['all'];
        $page = (int) ($ctx['page'] ?? 0);

        if (count($all) <= 9) {
            $rows = $all;
            $page = 0;
        } else {
            $rows = array_slice($all, $page * self::LIST_PAGE, self::LIST_PAGE);
            if (!$rows) {
                $page = 0;
                $rows = array_slice($all, 0, self::LIST_PAGE);
            }
            if (($page + 1) * self::LIST_PAGE < count($all)) {
                $rows[] = ['key' => '__more', 'label' => 'More options...'];
            }
        }

        $rows[] = self::HOME;
        $ctx['page'] = $page;
        $ctx['offered'] = $this->offer($rows, 24);

        $sendRows = [];
        foreach ($rows as $i => $r) {
            $sendRows[] = array_filter(['title' => $ctx['offered'][$i]['label'], 'description' => $r['desc'] ?? null]);
        }

        $this->out($mobile, 'list', $body, $this->wati->sendInteractiveList($mobile, $body, $buttonText, $sendRows, $section));
    }

    /**
     * Every option in one text message, answered by number (or by name). Used
     * where there are more options than a WhatsApp list can hold (10 rows).
     */
    private function numbered(string $mobile, string $body, array &$ctx): void
    {
        $ctx['offered'] = $ctx['all'];
        $ctx['numbered'] = true;

        $lines = [];
        foreach ($ctx['offered'] as $i => $o) {
            $lines[] = ($i + 1) . '. ' . $o['label'];
        }

        // The example is looked up, not hard-coded: numbers shift when
        // departments are added or removed.
        $labels = array_column($ctx['offered'], 'label');
        $at = array_search('ORTHOPAEDICS', $labels, true);
        $at = $at === false ? 0 : $at;
        $example = 'for example ' . ($at + 1) . ' for ' . $labels[$at];

        $this->say($mobile, $body . "\nReply with the number, {$example}.\n\n" . implode("\n", $lines));
    }

    /**
     * Options plus a HOME choice: reply buttons when they fit (WhatsApp max 3),
     * else a short list. Records what was offered in $ctx.
     */
    private function choices(string $mobile, string $body, array $options, array &$ctx): void
    {
        $options[] = self::HOME;
        $ctx['offered'] = $this->offer($options, count($options) <= 3 ? 20 : 24);

        if (count($options) <= 3) {
            $this->buttons($mobile, $body, $ctx['offered']);

            return;
        }

        $rows = array_map(fn ($o) => ['title' => $o['label']], $ctx['offered']);
        $this->out($mobile, 'list', $body, $this->wati->sendInteractiveList($mobile, $body, 'Choose', $rows, 'Options'));
    }

    /** A free-text question with a lone HOME button to leave the flow. */
    private function ask(string $mobile, string $body, array &$ctx): void
    {
        $ctx['offered'] = $this->offer([self::HOME], 20);
        $this->buttons($mobile, $body, $ctx['offered']);
    }

    private function buttons(string $mobile, string $body, array $offered): void
    {
        $this->out($mobile, 'buttons', $body, $this->wati->sendInteractiveButtons($mobile, $body, array_column($offered, 'label')));
    }

    private function say(string $mobile, string $text): void
    {
        $this->out($mobile, 'text', $text, $this->wati->sendSessionText($mobile, $text));
    }

    private function out(string $mobile, string $type, string $body, array $result): void
    {
        if (empty($result['ok'])) {
            \Log::warning('Chatbot send failed', ['mobile_tail' => substr($mobile, -4), 'type' => $type, 'result' => $result['body'] ?? null]);
        }

        DB::table('chat_messages')->insert([
            'channel' => 'whatsapp',
            'mobile' => $mobile,
            'direction' => 'out',
            'message_type' => $type,
            'body' => mb_substr($body, 0, 4000),
            'payload' => empty($result['ok']) ? json_encode($result['body'] ?? null) : null,
            'created_at' => now(),
        ]);
    }

    private function save(int $sessionId, string $state, array $ctx): void
    {
        DB::table('chat_sessions')->where('id', $sessionId)->update([
            'state' => $state,
            'context' => json_encode($ctx),
            'updated_at' => now(),
        ]);
    }
}
