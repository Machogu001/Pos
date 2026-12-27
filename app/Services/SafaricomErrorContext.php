<?php

namespace App\Services;

use Illuminate\Http\Client\Response;

class SafaricomErrorContext
{
    public function fromResponse(Response $response): array
    {
        $data = $response->json();
        if (! is_array($data)) {
            return [];
        }
        $context = [];
        foreach ([
            'errorCode' => 'safaricom_error_code',
            'requestId' => 'safaricom_request_id',
            'ResponseCode' => 'safaricom_response_code',
            'ConversationID' => 'safaricom_conversation_id',
            'OriginatorConversationID' => 'safaricom_originator_conversation_id',
            'OriginatorCoversationID' => 'safaricom_originator_conversation_id',
        ] as $field => $key) {
            $value = $data[$field] ?? null;
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (is_string($value) && preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/', $value)) {
                $context[$key] = $value;
            }
        }
        foreach (['errorMessage' => 'safaricom_error_message', 'ResponseDescription' => 'safaricom_response_description'] as $field => $key) {
            $message = $data[$field] ?? null;
            if (! is_string($message)) {
                continue;
            }
            $message = preg_replace('~https?://[^\s<>"\']+~i', '[redacted URL]', $message);
            $message = preg_replace('/\b(signature|password|passkey|token|access_token|consumer_key|consumer_secret|secret)\s*[:=]\s*[^\s,;&]+/i', '$1=[redacted]', $message);
            $message = preg_replace('/\bBearer\s+[a-zA-Z0-9._~+\/=-]+/i', 'Bearer [redacted]', $message);
            $context[$key] = mb_substr(str_replace(["\r", "\n"], ' ', $message), 0, 500);
        }

        return $context;
    }
}
