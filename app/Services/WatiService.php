<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

class WatiService
{
    public static function sendInvoice(
        $mobile,
        $patientName,
        $invoiceNo,
        $pdfUrl,
        $generatedAt,
        $templateName = null,
        $broadcastName = null
    ) {

        $tenantId = env('WATI_TENANT_ID');

        $url =
            env('WATI_BASE_URL') .
            '/' .
            $tenantId .
            '/api/v1/sendTemplateMessage' .
            '?whatsappNumber=91' .
            preg_replace('/\D/', '', $mobile);

        $payload = [

            'template_name' => $templateName ?? env('WATI_TEMPLATE_NAME'),

            'broadcast_name' => $broadcastName ?? env('WATI_BROADCAST_NAME'),

            'parameters' => [

                [
                    'name' => '1',
                    'value' => $pdfUrl
                ],

                [
                    'name' => '2',
                    'value' => $patientName
                ],

                [
                    'name' => '3',
                    'value' => $generatedAt
                ],

                [
                    'name' => '4',
                    'value' => $invoiceNo
                ]
            ]
        ];
        \Log::info('WATI URL', [
            'base_url' => env('WATI_BASE_URL'),
            'tenant_id' => env('WATI_TENANT_ID'),
        ]);
        return Http::withHeaders([

            'Authorization' =>
                'Bearer ' . env('WATI_API_KEY'),

            'Content-Type' =>
                'application/json'

        ])->post($url, $payload);
    }

    public function sendTemplateMessage(
        $mobileNo,
        $templateName,
        $broadcastName,
        $parameters
    ) {

        $tenantId = env('WATI_TENANT_ID');

        $url =
            env('WATI_BASE_URL') .
            '/' .
            $tenantId .
            '/api/v1/sendTemplateMessage' .
            '?whatsappNumber=' .
            $mobileNo;

        \Log::info('WATI TEMPLATE URL', [
            'url' => $url
        ]);

        $payload = [

            'template_name' => $templateName,

            'broadcast_name' => $broadcastName,

            'parameters' => $parameters
        ];

        $response = Http::withHeaders([

            'Authorization' =>
                'Bearer ' . env('WATI_API_KEY'),

            'Content-Type' =>
                'application/json'

        ])->post($url, $payload);

        \Log::info('WATI TEMPLATE RESPONSE', [
            'status' => $response->status(),
            'body' => $response->body()
        ]);

        return $response->json();
    }

    /*
    |--------------------------------------------------------------------------
    | Session (free-form) messages -- chatbot replies
    |--------------------------------------------------------------------------
    | Only deliverable inside WhatsApp's 24-hour window after the patient last
    | messaged us, which is always true for a reply to an inbound message.
    | WATI limits: reply buttons max 3 x 20 chars; list max 10 rows x 24 chars.
    */

    private function sessionUrl(string $path, string $mobile10): string
    {
        return env('WATI_BASE_URL') . '/' . env('WATI_TENANT_ID') . '/api/v1/' . $path
            . '?whatsappNumber=91' . preg_replace('/\D/', '', $mobile10);
    }

    private function sessionPost(string $url, array $payload): array
    {
        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . env('WATI_API_KEY'),
            'Content-Type' => 'application/json',
        ])->post($url, $payload);

        \Log::info('WATI SESSION RESPONSE', ['status' => $response->status(), 'body' => $response->body()]);

        return ['ok' => $response->successful() && ($response->json('result') !== false), 'body' => $response->json()];
    }

    public function sendSessionText(string $mobile10, string $text): array
    {
        $url = env('WATI_BASE_URL') . '/' . env('WATI_TENANT_ID') . '/api/v1/sendSessionMessage/91'
            . preg_replace('/\D/', '', $mobile10) . '?messageText=' . rawurlencode($text);

        $response = Http::withHeaders(['Authorization' => 'Bearer ' . env('WATI_API_KEY')])->post($url);

        \Log::info('WATI SESSION TEXT RESPONSE', ['status' => $response->status(), 'body' => $response->body()]);

        return ['ok' => $response->successful() && ($response->json('result') !== false), 'body' => $response->json()];
    }

    /** @param string[] $buttons up to 3 labels, each <= 20 chars */
    public function sendInteractiveButtons(string $mobile10, string $body, array $buttons, ?string $footer = null): array
    {
        $buttons = array_slice(array_values($buttons), 0, 3);

        return $this->sessionPost($this->sessionUrl('sendInteractiveButtonsMessage', $mobile10), array_filter([
            'body' => $body,
            'footer' => $footer,
            'buttons' => array_map(fn ($b) => ['text' => mb_substr($b, 0, 20)], $buttons),
        ]));
    }

    /**
     * @param array<int, array{title: string, description?: string}> $rows up to 10, title <= 24 chars
     */
    public function sendInteractiveList(string $mobile10, string $body, string $buttonText, array $rows, ?string $sectionTitle = null): array
    {
        $rows = array_map(fn ($r) => array_filter([
            'title' => mb_substr($r['title'], 0, 24),
            'description' => isset($r['description']) ? mb_substr($r['description'], 0, 72) : null,
        ]), array_slice(array_values($rows), 0, 10));

        return $this->sessionPost($this->sessionUrl('sendInteractiveListMessage', $mobile10), [
            'body' => $body,
            'buttonText' => mb_substr($buttonText, 0, 20),
            'sections' => [['title' => mb_substr($sectionTitle ?? 'Options', 0, 24), 'rows' => $rows]],
        ]);
    }
}
