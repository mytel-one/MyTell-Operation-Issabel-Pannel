<?php
// CLI-only adapter for tests/registration_lab.py. Never uses the production AMI
// constructor, configuration DB, credentials, network listener or user records.
if (PHP_SAPI !== 'cli') exit(1);
$lib = isset($argv[1]) ? realpath($argv[1]) : FALSE;
$port = (int)getenv('MYTEL_REGISTRATION_PORT');
if (!$lib || !is_file($lib . '/paloControlPanelStatus.class.php') || $port < 1024 || in_array($port,array(5038,5060),TRUE)) exit(2);
require_once $lib . '/AGI_AsteriskManager2.class.php';
require_once $lib . '/paloInterfaceSSE.class.php';
require_once $lib . '/mytelRequestSecurity.php';
if (is_file($lib . '/mytelEndpointContacts.php')) require_once $lib . '/mytelEndpointContacts.php';
function _tr($value) { return $value; }
function getTrunks($unused) { return array(); }
class RegistrationLabDirectory {
    public $errMsg = '';
    private $layout;
    function __construct($layout = FALSE) { $this->layout = $layout; }
    function fetchTable($sql, $assoc = FALSE, $params = array()) {
        if (!$this->layout && strpos($sql, 'FROM devices') !== FALSE) {
            $rows = array();
            foreach (array('9401','9402','9403') as $number) $rows[] = array(
                'channel'=>'PJSIP/'.$number, 'tech'=>'pjsip', 'extension'=>$number, 'description'=>'Synthetic registration '.$number);
            if (getenv('MYTEL_REGISTRATION_WITH_SIP') === '1') $rows[] = array(
                'channel'=>'SIP/9501','tech'=>'sip','extension'=>'9501','description'=>'Synthetic legacy registration 9501');
            return $rows;
        }
        return array();
    }
    function getFirstRowQuery($sql, $assoc = FALSE, $params = array()) { return array(); }
    function disconnect() {}
}
$source = file_get_contents($lib . '/paloControlPanelStatus.class.php');
// Preserve the actual snapshot constructor's handler allowlist. Registering
// every msg_* method here would hide a missing production allowlist entry.
if (!preg_match('/\$snapshotOnly\s*&&\s*!in_array\(\$regs\[1\],\s*array\((.*?)\)\)\)\s*continue;/s', $source, $policy)) {
    fwrite(STDERR,"Snapshot event policy changed; update the isolated adapter.\n"); exit(6);
}
preg_match_all("/'([A-Za-z0-9_]+)'/", $policy[1], $eventNames);
$allowedEvents = $eventNames[1];
$start = strpos($source, 'class paloControlPanelStatus ');
if ($start === FALSE) exit(3);
// Only dependency loading and construction are adapted. Every snapshot method,
// event handler, contact normalizer and AMI parser is the actual supplied code.
$source = str_replace('__DIR__', var_export($lib,TRUE), substr($source,$start));
eval($source);
$panel = (new ReflectionClass('paloControlPanelStatus'))->newInstanceWithoutConstructor();
function registrationSet($panel,$name,$value) {
    $property = new ReflectionProperty('paloControlPanelStatus',$name);
    $property->setAccessible(TRUE); $property->setValue($panel,$value);
}
$deadline = microtime(TRUE) + 5;
$ami = new AGI_AsteriskManager2(); $ami->setDeadline($deadline);
if (!$ami->connect('127.0.0.1:'.$port,'registration-lab',getenv('MYTEL_REGISTRATION_SECRET'),'off')) exit(4);
$empty = array_fill_keys(array('phones','iptrunks','conferences','parkinglots','queues'),array());
$empty['dahdi'] = array('chan2span'=>array(),'spans'=>array());
registrationSet($panel,'_ami',$ami);
registrationSet($panel,'_db',new RegistrationLabDirectory());
registrationSet($panel,'_dbConfig',new RegistrationLabDirectory(TRUE));
registrationSet($panel,'_internalState',$empty);
registrationSet($panel,'_actionid','registration-lab-'.bin2hex(random_bytes(8)));
registrationSet($panel,'_snapshotOnly',TRUE);
registrationSet($panel,'_snapshotDeadline',$deadline);
registrationSet($panel,'_collectionStarted',microtime(TRUE));
foreach (get_class_methods($panel) as $method) if (strpos($method,'msg_') === 0 && in_array(substr($method,4),$allowedEvents,TRUE))
    $ami->add_event_handler(substr($method,4),array($panel,$method));
try {
    $snapshot = $panel->snapshot();
    if (isset($snapshot['error'])) { fwrite(STDERR,'Collector error: '.$snapshot['error']."\n"); exit(5); }
    $phones = array();
    foreach ($snapshot['pbxchanges'] as $object) if ($object['objtype'] === 'phones') $phones[$object['extension']] = $object;
    echo json_encode(array('timestamp'=>$snapshot['timestamp'],'phones'=>$phones),JSON_UNESCAPED_SLASHES),"\n";
} finally { $panel->shutdown(); }
