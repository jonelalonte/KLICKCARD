<?php
// =============================================
// KLICKCARD FIREBASE CONFIGURATION
// SSL + CURL + FIREBASE CONNECTION FIX
// =============================================

// =============================================
// FIREBASE DATABASE URL
// =============================================

if (!defined('FIREBASE_URL')) {
    $envFirebaseUrl = getenv('FIREBASE_URL') ?: ($_ENV['FIREBASE_URL'] ?? '');
    define(
        'FIREBASE_URL',
        $envFirebaseUrl !== ''
            ? $envFirebaseUrl
            : 'https://klickcard-default-rtdb.firebaseio.com'
    );
}

// =============================================
// SSL CERTIFICATE AUTO-DETECTION
// =============================================

if (!function_exists('resolveFirebaseCaBundle')) {
    function resolveFirebaseCaBundle(): ?string
    {
        $candidates = [
            getenv('FIREBASE_CA_BUNDLE') ?: '',
            ini_get('curl.cainfo') ?: '',
            ini_get('openssl.cafile') ?: '',
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
            '/etc/ssl/ca-bundle.pem',
            'C:/xampp/php/extras/ssl/cacert.pem',
            'C:/php/extras/ssl/cacert.pem',
        ];

        foreach ($candidates as $path) {
            if ($path !== '' && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }
}

$resolvedCaBundle = resolveFirebaseCaBundle();

if ($resolvedCaBundle !== null) {
    if (!ini_get('curl.cainfo')) {
        @ini_set('curl.cainfo', $resolvedCaBundle);
    }

    if (!ini_get('openssl.cafile')) {
        @ini_set('openssl.cafile', $resolvedCaBundle);
    }
}

// =============================================
// DEFAULT DISCOUNT
// =============================================

if (!function_exists('getDefaultDiscountPercent')) {
    function getDefaultDiscountPercent(): float
    {
        return 10.0;
    }
}

// =============================================
// FIREBASE REQUEST
// =============================================

if (!function_exists('firebaseRequest')) {
    function firebaseRequest(
        string $path,
        string $method = 'GET',
        $payload = null
    ): array {

        $baseUrl = rtrim(FIREBASE_URL, '/');
        $cleanPath = trim($path, '/');

        if ($cleanPath === '') {
            return [
                'ok' => false,
                'status' => 0,
                'data' => null,
                'error' => 'Firebase path is empty.'
            ];
        }

        // Encode Firebase path
        $url = $baseUrl . '/' .
            str_replace('%2F', '/', rawurlencode($cleanPath)) .
            '.json';

        $method = strtoupper($method);

        // =========================================
        // JSON ENCODING
        // =========================================

        $jsonBody = null;

        if ($payload !== null) {
            $jsonBody = json_encode(
                $payload,
                JSON_UNESCAPED_UNICODE
            );

            if ($jsonBody === false) {
                return [
                    'ok' => false,
                    'status' => 0,
                    'data' => null,
                    'error' => 'JSON encoding failed: ' .
                        json_last_error_msg()
                ];
            }
        }

        // =========================================
        // SSL CERTIFICATE RESOLUTION
        // =========================================

        $caBundle = resolveFirebaseCaBundle();

        // =========================================
        // CURL CONNECTION
        // =========================================

        if (
            extension_loaded('curl') &&
            function_exists('curl_init')
        ) {

            $ch = curl_init();

            if ($ch === false) {
                return [
                    'ok' => false,
                    'status' => 0,
                    'data' => null,
                    'error' => 'Unable to initialize cURL.'
                ];
            }

            $options = [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,

                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => 30,

                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json'
                ],

                // SECURE SSL SETTINGS
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,

                CURLOPT_FOLLOWLOCATION => false,
            ];

            if ($caBundle !== null) {
                $options[CURLOPT_CAINFO] = $caBundle;
            }

            if ($jsonBody !== null) {
                $options[CURLOPT_POSTFIELDS] = $jsonBody;
            }

            curl_setopt_array($ch, $options);

            $response = curl_exec($ch);

            $curlError = curl_error($ch);

            $httpStatus = (int) curl_getinfo(
                $ch,
                CURLINFO_HTTP_CODE
            );

            if (PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }

            if ($response === false) {
                return [
                    'ok' => false,
                    'status' => $httpStatus,
                    'data' => null,
                    'error' =>
                        'Firebase cURL Error: ' .
                        $curlError .
                        ' | PHP: ' . PHP_VERSION .
                        ' | INI: ' .
                        (php_ini_loaded_file() ?: 'Not Found') .
                        ' | CAINFO: ' . ($caBundle ?? 'System Default')
                ];
            }

        } else {

            // =====================================
            // STREAM FALLBACK
            // =====================================

            if (
                !filter_var(
                    ini_get('allow_url_fopen'),
                    FILTER_VALIDATE_BOOLEAN
                )
            ) {
                return [
                    'ok' => false,
                    'status' => 0,
                    'data' => null,
                    'error' =>
                        'cURL disabled and allow_url_fopen OFF.'
                ];
            }

            $headers = [
                'Content-Type: application/json',
                'Accept: application/json'
            ];

            if ($jsonBody !== null) {
                $headers[] =
                    'Content-Length: ' . strlen($jsonBody);
            }

            $sslContext = [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ];

            if ($caBundle !== null) {
                $sslContext['cafile'] = $caBundle;
            }

            $contextOptions = [
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $jsonBody ?? '',
                    'ignore_errors' => true,
                    'timeout' => 30,
                ],
                'ssl' => $sslContext,
            ];

            $context = stream_context_create($contextOptions);

            $response = @file_get_contents(
                $url,
                false,
                $context
            );

            $httpStatus = 0;

            $responseHeaders = $http_response_header ?? [];

            foreach ($responseHeaders as $header) {
                if (
                    preg_match(
                        '#^HTTP/\S+\s+(\d{3})#',
                        $header,
                        $matches
                    )
                ) {
                    $httpStatus = (int) $matches[1];
                }
            }

            if ($response === false) {
                $lastError = error_get_last();

                return [
                    'ok' => false,
                    'status' => $httpStatus,
                    'data' => null,
                    'error' =>
                        'Firebase Stream Error: ' .
                        ($lastError['message'] ?? 'Unknown error')
                ];
            }
        }

        // =========================================
        // DECODE FIREBASE RESPONSE
        // =========================================

        $decoded = json_decode($response, true);

        $firebaseError = (
            is_array($decoded) &&
            isset($decoded['error'])
        );

        $success = (
            $httpStatus >= 200 &&
            $httpStatus < 300 &&
            !$firebaseError &&
            json_last_error() === JSON_ERROR_NONE
        );

        // =========================================
        // RETURN RESULT
        // =========================================

        return [
            'ok' => $success,
            'status' => $httpStatus,
            'data' => $decoded,

            'error' => $success
                ? null
                : (
                    $firebaseError
                        ? (string) $decoded['error']
                        : (
                            json_last_error() !== JSON_ERROR_NONE
                                ? 'Invalid Firebase JSON response.'
                                : 'HTTP ' . $httpStatus
                        )
                )
        ];
    }
}