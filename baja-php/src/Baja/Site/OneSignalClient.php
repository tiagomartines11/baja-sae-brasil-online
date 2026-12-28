<?php

namespace Baja\Site;

use Baja\Url;

/**
 * Sends a phone notification through OneSignal.
 *
 * Who it reaches is decided by Baja\Site\PushAudience (BAJAAPP-115): one
 * team's subscribers in one event, or everyone subscribed to one event.
 * Never a tag without the event in it.
 */
class OneSignalClient
{
    /** @var callable(array): mixed|null stands in for the HTTP call, in tests only */
    private static $transport = null;

    /**
     * Tests only: hand every notification to $transport (it receives the
     * request body as an array) instead of calling OneSignal. Null goes
     * back to the real call.
     */
    public static function useTransport(?callable $transport): void
    {
        self::$transport = $transport;
    }

    /**
     * @param string     $url       what the notification opens when tapped: an address of the app
     *                              (ResultsInTheApp), or a path inside the event's old results site
     * @param int|string $carFilter a team number of the event, or 0 / '' for everyone in the event.
     *                              The caller checks it is one of the event's teams (PushAudience::teamsOfEvent).
     * @param string|null $eventoId the event the notification is about; the request's event when null
     */
    public static function sendMessage($title, $message, $url = "", $carFilter = 0, ?string $eventoId = null){
        global $_oneSignalAuth;

        $eventoId ??= (string) ($_SERVER['REDIRECT_EVENT'] ?? '');
        $fields = self::payload((string) $title, (string) $message, (string) $url, (string) $carFilter, $eventoId);

        if (self::$transport !== null) {
            return (self::$transport)($fields);
        }

        // Without the key nothing can be sent; do not try (a dev or test
        // stack has none).
        if ((string) $_oneSignalAuth === '') {
            error_log("OneSignal: no ONESIGNAL_AUTH configured; notification not sent");
            return false;
        }

        $jsonFields = json_encode($fields);

        // Debug logging
        error_log("OneSignal Request: " . $jsonFields);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://api.onesignal.com/notifications");
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json; charset=utf-8',
            'Authorization: Basic ' . $_oneSignalAuth
        ));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, TRUE);
        curl_setopt($ch, CURLOPT_HEADER, FALSE);
        curl_setopt($ch, CURLOPT_POST, TRUE);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonFields);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, FALSE);
        // Without limits a service that does not answer holds a PHP worker for minutes.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // Debug logging
        error_log("OneSignal Response: HTTP $httpCode - $response");

        if ($httpCode != 200) {
            error_log("OneSignal API Error: HTTP $httpCode - Response: $response - Curl error: $curlError");
        }

        return $response;
    }

    /**
     * The request body OneSignal receives: the texts, and a filter naming
     * the event (PushAudience).
     */
    public static function payload(string $title, string $message, string $url, string $carFilter, string $eventoId): array
    {
        $fields = array(
            'app_id' => "2d1b50b2-362f-49c1-a854-3c8c7e0db587",
            'contents' => array("en" => $message),
            'headings' => array("en" => $title),
        );

        if ($carFilter !== '' && $carFilter !== '0') {
            $fields['include_external_user_ids'] = array();
            $fields['filters'] = PushAudience::teamFilter($eventoId, $carFilter);
        } else {
            $fields['filters'] = PushAudience::everyoneFilter($eventoId);
        }

        if (str_starts_with($url, Url::subdomain('app'))) {
            $fields['url'] = $url;
        } elseif ($url) {
            // What an administrator types (juiz/admin_push.php) stays on our site.
            $fields['url'] = "/" . $eventoId . "/" . $url;
        }

        return $fields;
    }
}