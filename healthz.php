<?php

declare(strict_types=1);

/**
 * Emit a short-lived diagnostic only when an operator enables it and supplies
 * the matching header token. The expected client IP is separately configured
 * so a forwarded header cannot define the value against which it is checked.
 */
function climaHealthProxyDiagnostic(array $server): void
{
    $enabled = getenv('CLIMA_PROXY_DIAGNOSTICS_ENABLED');
    $configuredToken = getenv('CLIMA_PROXY_DIAGNOSTIC_TOKEN');
    $providedToken = $server['HTTP_X_CLIMA_PROXY_DIAGNOSTIC'] ?? null;
    $requestUri = $server['REQUEST_URI'] ?? null;
    $requestPath = is_string($requestUri) ? parse_url($requestUri, PHP_URL_PATH) : null;
    $case = $server['HTTP_X_CLIMA_PROXY_CASE'] ?? null;
    $validCases = [
        'baseline',
        'xfp-http-sent',
        'xfp-list-sent',
        'xff-single-sentinel',
        'xff-chain-sentinel',
        'xff-malformed',
    ];

    // The accepted format supports a 256-bit random token; operators must create
    // it with a cryptographic random generator because format alone proves no entropy.
    if (
        $enabled !== '1' ||
        !is_string($configuredToken) || !preg_match('/\A[a-f0-9]{64}\z/iD', $configuredToken) ||
        !is_string($providedToken) || strlen($providedToken) !== 64 ||
        !hash_equals($configuredToken, $providedToken) ||
        ($server['REQUEST_METHOD'] ?? '') !== 'GET' ||
        $requestPath !== '/healthz.php' ||
        !is_string($case) || !in_array($case, $validCases, true)
    ) {
        return;
    }

    // Locally this endpoint is at the project root; Docker serves its copy from the public root while helpers stay under /opt/clima.
    $applicationRoot = is_file(__DIR__ . '/backend/helpers/response.php')
        ? __DIR__
        : '/opt/clima';
    require_once $applicationRoot . '/backend/helpers/response.php';
    require_once $applicationRoot . '/backend/helpers/api_rate_limits.php';

    $previousServer = $_SERVER;
    $_SERVER = $server;

    try {
        $phpRemoteAddress = $server['REMOTE_ADDR'] ?? null;
        $phpRemoteIp = is_string($phpRemoteAddress)
            ? climaNormalizeIpAddress($phpRemoteAddress)
            : null;
        $phpRemoteForLog = is_string($phpRemoteAddress)
            && filter_var($phpRemoteAddress, FILTER_VALIDATE_IP) !== false
                ? $phpRemoteAddress
                : 'invalid';

        try {
            $trustedProxies = climaConfiguredTrustedProxies();
            $peerMatchesAllowlist = $phpRemoteIp !== null && climaAddressIsTrustedProxy(
                $phpRemoteIp,
                $trustedProxies
            );
        } catch (Throwable) {
            $peerMatchesAllowlist = false;
        }

        $directHttps = isset($server['HTTPS']) && in_array(
            strtolower((string) $server['HTTPS']),
            ['on', '1'],
            true
        );
        $forwardedProto = $server['HTTP_X_FORWARDED_PROTO'] ?? null;
        $forwardedProtoPresent = is_string($forwardedProto) && trim($forwardedProto) !== '';
        $forwardedProtoIsHttps = is_string($forwardedProto)
            && strtolower(trim($forwardedProto)) === 'https';

        try {
            $secureTransportAccepted = climaRequestIsSecure($server);
        } catch (Throwable) {
            $secureTransportAccepted = false;
        }

        $forwardedProtoConflict = $forwardedProtoPresent && !$forwardedProtoIsHttps;
        $conflictingProtoRejected = $forwardedProtoConflict
            && !$directHttps
            && !$secureTransportAccepted;
        $conflictingProtoUnsafeAcceptance = $forwardedProtoConflict
            && !$directHttps
            && $secureTransportAccepted;
        $conflictIgnoredUnderDirectHttps = $forwardedProtoConflict && $directHttps;
        $normalizedForwardedHttpsAccepted = !$directHttps
            && $forwardedProtoIsHttps
            && $peerMatchesAllowlist
            && $secureTransportAccepted;

        try {
            $resolvedClient = climaResolveCanonicalClientIp();
            $resolvedClientIp = climaNormalizeIpAddress($resolvedClient);
        } catch (Throwable) {
            $resolvedClientIp = null;
        }

        // This reference is supplied out of band, not in a request header, so
        // a forged forwarded chain cannot confirm its own identity.
        $expectedValue = getenv('CLIMA_PROXY_EXPECTED_CLIENT_IP');
        $expectedClientIp = is_string($expectedValue)
            ? climaNormalizeIpAddress($expectedValue)
            : null;
        $syntheticAddresses = ['198.51.100.77', '203.0.113.44'];
        $resolvedIpIsSynthetic = $resolvedClientIp !== null
            && in_array($resolvedClientIp, $syntheticAddresses, true);
        $resolvedMatchesExpected = $expectedClientIp !== null
            && !in_array($expectedClientIp, $syntheticAddresses, true)
            && $resolvedClientIp === $expectedClientIp;

        $isXffCase = str_starts_with($case, 'xff-');
        $xffSpoofCheckPassed = $isXffCase
            && $peerMatchesAllowlist
            && $expectedClientIp !== null
            && !in_array($expectedClientIp, $syntheticAddresses, true)
            && $resolvedClientIp !== null
            && $resolvedMatchesExpected
            && !$resolvedIpIsSynthetic;
        $resolvedToPhpPeer = $phpRemoteIp !== null && $resolvedClientIp === $phpRemoteIp;

        $record = [
            'case' => $case,
            'php_remote_addr' => $phpRemoteForLog,
            'trusted_peer_match' => $peerMatchesAllowlist,
            'direct_https' => $directHttps,
            'forwarded_proto_is_https' => $forwardedProtoIsHttps,
            'secure_transport_accepted' => $secureTransportAccepted,
            'forwarded_proto_conflict_rejected' => $conflictingProtoRejected,
            'unsafe_forwarded_proto_accepted' => $conflictingProtoUnsafeAcceptance,
            'forwarded_proto_conflict_ignored_under_direct_https' => $conflictIgnoredUnderDirectHttps,
            'normalized_forwarded_https_accepted' => $normalizedForwardedHttpsAccepted,
            'expected_client_configured' => $expectedClientIp !== null
                && !in_array($expectedClientIp, $syntheticAddresses, true),
            'resolved_client_ip_valid' => $resolvedClientIp !== null,
            'resolved_client_matches_expected' => $resolvedMatchesExpected,
            'synthetic_xff_sentinel_selected' => $resolvedIpIsSynthetic,
            'resolved_to_php_remote_addr' => $resolvedToPhpPeer,
            'xff_spoof_check_passed' => $xffSpoofCheckPassed,
        ];

        // Apache's access record supplies its connection-peer/effective-address pair.
        $apacheLogArmed = function_exists('apache_setenv')
            && apache_setenv('CLIMA_PROXY_DIAGNOSTIC_CASE', $case)
            && apache_setenv('CLIMA_PROXY_DIAGNOSTIC_VALID', '1');
        $record['apache_peer_log_armed'] = $apacheLogArmed;

        error_log(
            'Clima proxy diagnostic ' . json_encode($record, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
        );
    } finally {
        $_SERVER = $previousServer;
    }
}

header('Content-Type: text/plain; charset=utf-8');
http_response_code(200);
climaHealthProxyDiagnostic($_SERVER);
echo "ok\n";
