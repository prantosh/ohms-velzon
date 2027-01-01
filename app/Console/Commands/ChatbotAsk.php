<?php

namespace App\Console\Commands;

use App\Services\ChatbotAiService;
use Illuminate\Console\Command;

/** Try the chatbot's AI reply locally; nothing is sent on WhatsApp. */
class ChatbotAsk extends Command
{
    protected $signature = 'chatbot:ask {question}';

    protected $description = 'Show the AI reply to a patient question (billed API call)';

    public function handle(ChatbotAiService $ai): int
    {
        $answer = $ai->answer((string) $this->argument('question'));

        $this->line($answer ?? '(no AI answer: the bot would reply as it does without AI; see the log if this is unexpected)');

        return self::SUCCESS;
    }
}
