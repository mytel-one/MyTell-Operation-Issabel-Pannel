<?php
// MyTel, 2026-11-28. A sanitized view of Asterisk routing contacts, not packet sources.
// ViaAddr/ViaPort are the client-advertised last Via sent-by, never a received-IP claim.
function mytelContactAddress($value)
{
    if (!is_string($value)) return NULL;
    $value = trim($value, " \t[]");
    if ($value === '' || strlen($value) > 253 || preg_match('/[\x00-\x20\x7f]/', $value) ||
        in_array(strtolower($value), array('0.0.0.0','::','-none-','unknown','(unspecified)','<unknown>'), TRUE)) return NULL;
    if (filter_var($value, FILTER_VALIDATE_IP) !== FALSE) {
        $value = inet_ntop(inet_pton($value));
        return in_array($value, array('0.0.0.0','::'), TRUE) ? NULL : $value;
    }
    foreach (explode('.', $value) as $label) {
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/D', $label)) return NULL;
    }
    return strtolower($value);
}

function mytelContactPort($value)
{
    if ((!is_string($value) && !is_int($value)) || !ctype_digit((string)$value)) return NULL;
    $port = (int)$value;
    return $port >= 1 && $port <= 65535 ? $port : NULL;
}

function mytelParseContactUri($uri)
{
    if (!is_string($uri) || strlen($uri) > 4096 || preg_match('/[\r\n\x00]/', $uri) ||
        !preg_match('~\bsips?:~i', $uri, $scheme, PREG_OFFSET_CAPTURE)) return NULL;
    $start = $scheme[0][1];
    $text = substr($uri, $start);
    $text = substr($text, 0, strcspn($text, " \t\r\n>,"));
    $secure = stripos($text, 'sips:') === 0;
    $body = substr($text, strpos($text, ':') + 1);
    // Ignore all user information, including passwords, before parsing the host.
    // URI parameters and headers can contain @; they are never userinfo.
    $withoutHeaders = explode('?', $body, 2)[0];
    $parts = explode(';', $withoutHeaders, 2);
    $authority = $parts[0];
    $at = strrpos($authority, '@');
    $hostPort = $at === FALSE ? $authority : substr($authority, $at + 1);
    $parameters = isset($parts[1]) ? $parts[1] : '';
    if (isset($hostPort[0]) && $hostPort[0] === '[') {
        if (!preg_match('/^\[([^\]]+)\](?::([0-9]{1,5}))?$/D', $hostPort, $match)) return NULL;
    } elseif (!preg_match('/^([^:]+)(?::([0-9]{1,5}))?$/D', $hostPort, $match)) return NULL;
    $address = mytelContactAddress($match[1]);
    if (is_null($address)) return NULL;
    $transport = NULL;
    if (preg_match('/(?:^|;)transport=(UDP|TCP|TLS|WS|WSS)(?:;|$)/i', $parameters, $protocol))
        $transport = strtoupper($protocol[1]);
    elseif ($secure) $transport = 'TLS';
    return array('address'=>$address, 'port'=>isset($match[2]) ? mytelContactPort($match[2]) : NULL,
        'transport'=>$transport, '_identity'=>hash('sha256', $text));
}

function mytelNormalizeContact($row, $now, $source = 'contact-uri')
{
    if (!is_array($row)) return NULL;
    $uri = isset($row['Uri']) ? $row['Uri'] : (isset($row['URI']) ? $row['URI'] : NULL);
    $parsed = mytelParseContactUri($uri);
    if (is_null($parsed)) return NULL;
    $expires = isset($row['ExpirationTime']) && is_numeric($row['ExpirationTime']) && (float)$row['ExpirationTime'] >= 0 ? (int)$row['ExpirationTime'] : NULL;
    if (!is_null($expires) && $expires > 0 && $expires <= $now) return NULL;
    $status = isset($row['Status']) && is_string($row['Status']) ? $row['Status'] : 'Unknown';
    if (!in_array($status, array('Reachable','Unreachable','NonQualified','Unknown'), TRUE)) $status = 'Unknown';
    $reachable = $status === 'Reachable' ? TRUE : ($status === 'Unreachable' ? FALSE : NULL);
    $identity = isset($row['ObjectName']) && is_string($row['ObjectName']) ? $row['ObjectName'] : $parsed['_identity'];
    return array('id'=>substr(hash('sha256', $identity . ':' . $parsed['_identity']), 0, 32),
        'address'=>$parsed['address'], 'port'=>$parsed['port'], 'transport'=>$parsed['transport'],
        'address_source'=>$source,
        'via_address'=>isset($row['ViaAddr']) ? mytelContactAddress($row['ViaAddr']) : NULL,
        'via_port'=>isset($row['ViaPort']) ? mytelContactPort($row['ViaPort']) : NULL,
        'status'=>$status, 'reachable'=>$reachable,
        'expires_at'=>$expires > 0 ? $expires : NULL, 'permanent'=>is_null($expires) ? NULL : $expires === 0,
        'roundtrip_ms'=>$reachable === TRUE && isset($row['RoundtripUsec']) && is_numeric($row['RoundtripUsec']) && (float)$row['RoundtripUsec'] >= 0 ? (float)$row['RoundtripUsec'] / 1000 : NULL);
}

function mytelBasicContactList($text)
{
    if (!is_string($text)) return array();
    $contacts = array();
    foreach (explode(',', $text) as $entry) {
        $contact = mytelNormalizeContact(array('Uri'=>$entry), time(), 'endpoint-contact-uri');
        if (!is_null($contact)) $contacts[$contact['id']] = $contact;
    }
    return array_values($contacts);
}

function mytelApplyContactSnapshot(&$endpoint, $contacts, $known, $detailsKnown, $isPhone, $source)
{
    $unique = array();
    foreach ($contacts as $contact) if (is_array($contact) && isset($contact['id'], $contact['address'])) $unique[$contact['id']] = $contact;
    ksort($unique, SORT_STRING);
    $contacts = array_values($unique);
    $ips = $transports = array(); $reachable = $unreachable = $unknown = 0;
    foreach ($contacts as $contact) {
        if (filter_var($contact['address'], FILTER_VALIDATE_IP) !== FALSE) $ips[$contact['address']] = TRUE;
        if (!is_null($contact['transport'])) $transports[$contact['transport']] = TRUE;
        if ($contact['reachable'] === TRUE) $reachable++;
        elseif ($contact['reachable'] === FALSE) $unreachable++;
        else $unknown++;
    }
    $endpoint['contacts'] = $contacts;
    $endpoint['contact_count'] = count($contacts);
    $endpoint['contact_ips'] = array_keys($ips);
    sort($endpoint['contact_ips'], SORT_STRING);
    // This is a common literal address, never a guessed active contact.
    $addresses = array_unique(array_column($contacts, 'address'));
    $endpoint['ip'] = count($addresses) === 1 && count($ips) === 1 ? key($ips) : NULL;
    $endpoint['ip_source'] = is_null($endpoint['ip']) ? NULL : $source;
    $endpoint['transport'] = count($transports) === 1 && !in_array(NULL, array_column($contacts, 'transport'), TRUE) ? key($transports) : NULL;
    $endpoint['contacts_known'] = (bool)$known;
    $endpoint['contact_details_known'] = (bool)$detailsKnown;
    $endpoint['selected_contact_id'] = count($contacts) === 1 ? $contacts[0]['id'] : NULL;
    $endpoint['reachability'] = $reachable > 0 ? TRUE : ($unreachable > 0 && !$unknown ? FALSE : NULL);
    $endpoint['registration_known'] = FALSE;
    if ($isPhone && $known) {
        $dynamic = count(array_filter($contacts, function($contact) { return $contact['permanent'] === FALSE; }));
        $permanent = count(array_filter($contacts, function($contact) { return $contact['permanent'] === TRUE; }));
        if ($detailsKnown && count($contacts) > 0 && $permanent === count($contacts)) {
            $state = isset($endpoint['device_state']) && is_string($endpoint['device_state']) ?
                strtolower(str_replace(array(' ','_','+'),'', $endpoint['device_state'])) : '';
            $endpoint['registered'] = in_array($state,array('notinuse','inuse','busy','ringing','ringinuse','onhold'),TRUE);
            $endpoint['registration_basis'] = 'static-contact';
        } else {
            $endpoint['registered'] = count($contacts) > 0;
            $endpoint['registration_known'] = count($contacts) === 0 || ($detailsKnown && $dynamic > 0);
            $endpoint['registration_basis'] = count($contacts) > 0 ? 'contact' : 'no-contact';
        }
    }
}

function mytelSipPeerContacts($params)
{
    $address = isset($params['IPaddress']) ? mytelContactAddress($params['IPaddress']) : NULL;
    if (is_null($address)) return array();
    $status = isset($params['Status']) && is_string($params['Status']) ? $params['Status'] : '';
    $reachable = preg_match('/^(OK|LAGGED)\b/i', $status) ? TRUE : (stripos($status, 'UNREACHABLE') === 0 ? FALSE : NULL);
    $rtt = preg_match('/\(([0-9]+(?:\.[0-9]+)?)\s*ms\)/i', $status, $time) ? (float)$time[1] : NULL;
    $dynamic = isset($params['Dynamic']) && is_string($params['Dynamic']) ? strtolower($params['Dynamic']) : '';
    return array(array('id'=>substr(hash('sha256', (isset($params['ObjectName']) ? $params['ObjectName'] : '') . ':' . $address . ':' . (isset($params['IPport']) ? $params['IPport'] : '')),0,32),
        'address'=>$address, 'port'=>isset($params['IPport']) ? mytelContactPort($params['IPport']) : NULL,
        'transport'=>NULL, 'address_source'=>'sip-peer', 'via_address'=>NULL, 'via_port'=>NULL,
        'status'=>$reachable === TRUE ? 'Reachable' : ($reachable === FALSE ? 'Unreachable' : (strcasecmp($status,'Unmonitored') === 0 ? 'NonQualified' : 'Unknown')),
        'reachable'=>$reachable, 'expires_at'=>NULL, 'permanent'=>in_array($dynamic,array('yes','y','true','1'),TRUE) ? FALSE : (in_array($dynamic,array('no','n','false','0'),TRUE) ? TRUE : NULL),
        'roundtrip_ms'=>$reachable === TRUE ? $rtt : NULL));
}


function mytelApplySipPeerSnapshot(&$endpoint, $params)
{
    $contacts = mytelSipPeerContacts($params);
    $status = isset($params['Status']) && is_string($params['Status']) ? $params['Status'] : '';
    $dynamic = isset($params['Dynamic']) && is_string($params['Dynamic']) ? strtolower($params['Dynamic']) : NULL;
    $isDynamic = in_array($dynamic,array('yes','y','true','1'),TRUE);
    $binding = $isDynamic && count($contacts) === 1 &&
        filter_var($contacts[0]['address'], FILTER_VALIDATE_IP) !== FALSE && !is_null($contacts[0]['port']);
    // Dynamic peer.addr/port is its current registration binding; qualification
    // (UNKNOWN, Unmonitored, UNREACHABLE) is a different observation.
    if ($isDynamic && !$binding) $contacts = array();
    $endpoint['registered'] = $isDynamic ? $binding : strpos($status,'OK') === 0;
    $endpoint['device_state'] = $status === '' ? NULL : $status;
    $endpoint['registration_basis'] = $isDynamic ? ($binding ? 'dynamic-peer-contact' : 'no-contact') : 'peer-status';
    mytelApplyContactSnapshot($endpoint,$contacts,TRUE,TRUE,FALSE,'sip-peer');
    $endpoint['registration_known'] = $isDynamic;
}
