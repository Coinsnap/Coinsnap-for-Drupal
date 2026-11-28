<?php
namespace Drupal\drupalcommerce_coinsnap\Webhook;

// The reason the payment server gave for refusing a request, for the log and the admin form only.
final class ApiReason {
    public const MAX_LENGTH = 200;

    // The "message" of the API's JSON error answer as one line of plain text, or '' when there is none.
    public static function of(\Throwable $e): string {
        if (!method_exists($e, 'getResponseBody')) {
            return '';
        }
        $answer = json_decode((string) $e->getResponseBody(), true);
        $message = is_array($answer) && is_string($answer['message'] ?? null) ? $answer['message'] : '';
        $message = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', strip_tags($message))));
        if (function_exists('mb_substr')) {
            return mb_substr($message, 0, self::MAX_LENGTH);
        }
        return substr($message, 0, self::MAX_LENGTH);
    }
}
