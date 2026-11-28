<?php
// MyTel modifications, 2026-11-18: compatibility and request safety.
/*
  vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.6-3                                               |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
  $Id: paloControlPanelStatus.class.php, Thu 08 Apr 2021 05:37:16 PM EDT, nicolas@issabel.com
*/
require_once __DIR__ . '/mytelRequestSecurity.php';
require_once __DIR__ . '/mytelEndpointContacts.php';
require_once 'libs/misc.lib.php';
require_once 'libs/paloSantoDB.class.php';
require_once 'AGI_AsteriskManager2.class.php';
require_once 'paloInterfaceSSE.class.php';
require_once 'libs/paloSantoTrunk.class.php';

class paloControlPanelStatus extends paloInterfaceSSE
{
    private $_db = NULL;
    private $_dbConfig = NULL;
    private $_ami = NULL;
    private $_actionid = NULL;
    
    private $_internalState;
    private $_bModified = FALSE;
    private $_enumsInProgress = 0;
    private $_debug = FALSE;
    private $_bridges = array();
    private $_collectionDeltas = FALSE;
    private $_batchEvents = FALSE;
    private $_snapshotOnly = FALSE;
    private $_snapshotDeadline = NULL;
    private $_liveChannels = array();
    private $_collectionStarted = NULL;
    private $_parkingLotConfig = array();
    private $_parkedCalls = array();
    private $_parkingStatusKnown = FALSE;
    private $_endpointContactFallback = array();
    private $_endpointAors = array();
    private $_contactListRows = array();
    private $_contactListKnown = FALSE;
    private $_contactListPending = FALSE;
    private $_contactListDeadline = NULL;
    private $_contactListActionId = NULL;

    // Constructor - abrir conexión a base de datos y a AMI    
	function __construct($snapshotOnly = FALSE)
    {
        $this->_collectionStarted = microtime(TRUE);
        $this->_snapshotOnly = $snapshotOnly;
        $this->_snapshotDeadline = microtime(TRUE) + 5;
        global $arrConf;
        $this->_actionid = get_class($this).'-'.posix_getpid();
        
        foreach (array('phones', 'dahdi', 'iptrunks', 'conferences', 'parkinglots', 'queues') as $k)
            $this->_internalState[$k] = array();
        $this->_internalState['dahdi'] = array(
            'chan2span' =>  array(),    // Dado un channel, obtener el span que lo contiene
            'spans'     =>  array(),    // Información por span y luego por channel
        );
        
        $dsn = generarDSNSistema('asteriskuser', 'asterisk');
        $this->_db = new paloDB($dsn);
        if ($this->_db->errMsg != '') {
            $this->_errMsg = $this->_db->errMsg;
            $this->_db = NULL;
            return;            
        }
        
        $this->_dbConfig = new paloDB($arrConf['dsn_conn_database']);
        if ($this->_dbConfig->errMsg != '') {
            $this->_errMsg = $this->_dbConfig->errMsg;
            $this->_dbConfig = NULL;
            return;            
        }
        
        $this->_ami = new AGI_AsteriskManager2();
        $this->_ami->setDeadline($this->_snapshotDeadline);
        if (!$this->_ami->connect('localhost', 'admin', obtenerClaveAMIAdmin(), $snapshotOnly ? 'off' : 'on')) {
        	$this->_errMsg = _tr("Error when connecting to Asterisk Manager");
            $this->_ami = NULL;
            return;
        }
        
        // Instalar todos los manejadores según el nombre del método
        foreach (get_class_methods(get_class($this)) as $sMetodo) {
            $regs = NULL;
            if (preg_match('/^msg_(.+)$/', $sMetodo, $regs)) {
                if ($snapshotOnly && !in_array($regs[1], array('EndpointList', 'EndpointListComplete', 'ContactList', 'ContactListComplete',
                    'PeerEntry', 'PeerlistComplete', 'Status', 'StatusComplete', 'QueueParams', 'QueueEntry',
                    'QueueMember', 'QueueStatusComplete', 'MeetmeList', 'MeetmeListComplete', 'ParkedCall',
                    'ParkedCallsComplete', 'Parkinglot', 'ParkinglotsComplete', 'DAHDIShowChannels', 'DAHDIShowChannelsComplete'))) continue;
                if ($regs[1] != 'Default') {
                    $this->_ami->add_event_handler($regs[1], array($this, $sMetodo));
                }
            }
        }
        if ($this->_debug && method_exists($this, 'msg_Default'))
            $this->_ami->add_event_handler('*', array($this, 'msg_Default'));
    }
    
    /**************************************************************************/
    
    function createEmptyResponse()
    {
    	return array('pbxchanges' => array());
    }
    
    function isEmptyResponse($jsonResponse)
    {
        return (count($jsonResponse['pbxchanges']) == 0);
    }
    
    function findInitialStateDifferences(&$initialClientState, &$jsonResponse)
    {
        // Old cached clients continue to receive complete object updates.
        $this->_collectionDeltas = !$this->_snapshotOnly && (getParameter('collectiondeltas') == '1');
    	foreach (array('phones', 'dahdi', 'iptrunks', 'conferences', 'parkinglots', 'queues') as $k)
            if (!isset($initialClientState[$k])) $initialClientState[$k] = array();
        if (!isset($initialClientState['dahdi']))
            $initialClientState['dahdi'] = array();
    
        if (is_null($this->_ami) || !$this->_buildInternalState()) {
            $jsonResponse['error'] = $this->_errMsg ? $this->_errMsg : 'Unable to load the current PBX state.';
            return FALSE;
        }
        $r = $this->findEventStateDifferences($initialClientState, $jsonResponse);
        return $r;    
    }
    
    function snapshot()
    {
        $state = array();
        $response = $this->createEmptyResponse();
        $this->findInitialStateDifferences($state, $response);
        $response['snapshot'] = TRUE;
        $response['timestamp'] = time();
        require_once __DIR__ . '/mytelLiveSnapshot.php';
        $live = mytelBuildLiveSnapshot($this->_liveChannels, $this->_internalState['phones'], $this->_internalState['queues'], $response['timestamp'], $this->_internalState['iptrunks']);
        $response = array_merge($response, $live);
        // Reuse the same normalized own-channel records in the extension inspector.
        $byChannel = array();
        foreach ($live['live_channels'] as $channel) $byChannel[$channel['Channel']] = $channel;
        foreach ($response['pbxchanges'] as &$change) {
            if (isset($change['active'])) foreach ($change['active'] as &$active)
                if (isset($byChannel[$active['Channel']])) $active = $byChannel[$active['Channel']];
            unset($active);
        }
        unset($change);
        require_once __DIR__ . '/mytelCallActionService.php';
        $response = MytelCallActionService::decorateSnapshot($response, $this->_internalState['phones'], $this->_parkingLotConfig);
        $response['parked_calls'] = array_values($this->_parkedCalls);
        $response['parking_status_known'] = $this->_parkingStatusKnown;
        $response['generated_at'] = $response['timestamp'];
        $response['collection_ms'] = is_null($this->_collectionStarted) ? NULL : round((microtime(TRUE) - $this->_collectionStarted) * 1000, 1);
        return $response;
    }

    function setupBeforeEventLoop()
    {
        $this->_batchEvents = TRUE;
        $this->_ami->setDeadline(NULL);
    }

    function waitForEvents()
    {
        if (is_null($this->_ami) || is_null($this->_ami->socket)) return FALSE;
        if ($this->_ami->procesarPaquetes())
            $this->_ami->procesarActividad(0);
        else $this->_ami->procesarActividad(1);

        // Coalesce bursts before comparing state, at most four updates/second.
        // Initial enumeration must finish without delaying every AMI event.
        if ($this->_batchEvents) {
            $deadline = microtime(TRUE) + 0.25;
            while (!is_null($this->_ami->socket) && microtime(TRUE) < $deadline) {
                if (!$this->_ami->procesarPaquetes()) {
                    $this->_ami->procesarActividad(max(0, $deadline - microtime(TRUE)));
                }
            }
        }
        return !is_null($this->_ami->socket);
    }

    function findEventStateDifferences(&$currentClientState, &$jsonResponse)
    {
        if (!$this->_bModified) return TRUE;
        
        foreach (array('phones', 'iptrunks', 'conferences', 'parkinglots', 'queues'/*, 'dahdi'*/) as $objtype) {
        	if (!isset($currentClientState[$objtype]))
                $currentClientState[$objtype] = array();
            foreach ($this->_internalState[$objtype] as $k => $v) {
                if (!isset($currentClientState[$objtype][$k]) || $currentClientState[$objtype][$k] != $v) {
                	$changetype = isset($currentClientState[$objtype][$k]) ? 'update' : 'create';
                    $previous = isset($currentClientState[$objtype][$k]) ? $currentClientState[$objtype][$k] : array();
                    $currentClientState[$objtype][$k] = $v;
                    // Moving a phone between panels requires a complete object.
                    if ($this->_collectionDeltas && $changetype == 'update' &&
                        (!isset($v['current_area']) || $v['current_area'] == $previous['current_area'])) {
                        foreach (array('active', 'callers') as $field) {
                            if (!isset($v[$field])) continue;
                            $old = isset($previous[$field]) ? $previous[$field] : array();
                            $delta = array('upsert' => array(), 'remove' => array());
                            foreach ($v[$field] as $channel => $call) {
                                if (!isset($old[$channel]) || $old[$channel] != $call)
                                    $delta['upsert'][] = $call;
                            }
                            foreach ($old as $channel => $call) {
                                if (!isset($v[$field][$channel])) $delta['remove'][] = $call['Channel'];
                            }
                            unset($v[$field]);
                            if (count($delta['upsert']) || count($delta['remove']))
                                $v['collectionChanges'][$field] = $delta;
                        }
                    }
                    $v['objtype'] = $objtype;
                    $v['changetype'] = $changetype;
                    if (isset($v['active'])) $v['active'] = array_values($v['active']);
                    if (isset($v['callers'])) $v['callers'] = array_values($v['callers']);
                    $jsonResponse['pbxchanges'][] = $v;
                }
        	}
            foreach (array_keys($currentClientState[$objtype]) as $k) {
            	if (!isset($this->_internalState[$objtype][$k])) {
            		// Objeto ha desaparecido
                    unset($currentClientState[$objtype][$k]);
                    $jsonResponse['pbxchanges'][] = array(
                        'objtype'       =>  $objtype,
                        'changetype'    =>  'delete',
                        'key'           =>  $k,
                    );
            	}
            }
        }

        /* dahdi es especial porque no quiero exponer chan2span */
        if (!isset($currentClientState['dahdi']))
            $currentClientState['dahdi'] = array();
        foreach ($this->_internalState['dahdi']['spans'] as $k => $v) {
            
            if (!isset($currentClientState['dahdi'][$k]) || $currentClientState['dahdi'][$k] != $v) {
                $changetype = isset($currentClientState['dahdi'][$k]) ? 'update' : 'create';
                $currentClientState['dahdi'][$k] = $v;
                $v['objtype'] = 'dahdi';
                $v['changetype'] = $changetype;
                $v['span'] = $k;
                if (isset($v['active'])) $v['active'] = array_values($v['active']);
                $chanlist = array();
                foreach (array_keys($v['chan']) as $ch) {
                	$chanlist[] = array(
                        'chan'      =>  $ch,
                        'Alarm'     =>  $v['chan'][$ch]['Alarm'],
                        'active'    =>  array_values($v['chan'][$ch]['active'])
                    );
                }
                $v['chan'] = $chanlist;
                $jsonResponse['pbxchanges'][] = $v;
            }
        }
        foreach (array_keys($currentClientState['dahdi']) as $k) {
            if (!isset($this->_internalState['dahdi']['spans'][$k])) {
                // Objeto ha desaparecido
                unset($currentClientState['dahdi'][$k]);
                //$jsonResponse['delete']['dahdi'][] = $k;
                $jsonResponse['pbxchanges'][] = array(
                    'objtype'       =>  'dahdi',
                    'changetype'    =>  'delete',
                    'key'           =>  $k,
                );
            }
        }
        $jsonResponse['timestamp'] = time();
        $this->_bModified = FALSE;
        return TRUE;
    }

    private function _buildInternalState()
    {
        if (!$this->_loadStaticDataFromDatabase()) return FALSE;
        $this->_loadAreaAssignments();
        if (!$this->_updateStatusFromAsterisk()) return FALSE;
        $this->_bModified = TRUE;
        return TRUE;
    }
    
    /* Este procedimiento intenta cargar la información estática sobre los 
     * elementos monitoreados, como el hecho de que existen, desde la base de
     * datos. Sólo los elementos que consten en la estructura así formada serán
     * objeto de actualización a través de los eventos de AMI.
     * 
     * Esta implementación lee desde la base de datos de FreePBX */
    private function _loadStaticDataFromDatabase()
    {


        // Recoger todas las extensiones, con todas las tecnologías
		//VOIPIRAN
		/*
        if ($user !== "admin") {
            $recordset = $this->_db->fetchTable(
            "SELECT devices.dial AS channel, devices.tech AS tech, devices.id AS extension, devices.description AS description
            FROM devices
            INNER JOIN pymecall_panel_acl ON devices.id = pymecall_panel_acl.extension WHERE pymecall_panel_acl.user = '$user'
            ORDER BY CAST(devices.id AS SIGNED)",
            TRUE
        );
        }
        else {
        	$recordset = $this->_db->fetchTable(
                "SELECT dial AS channel, tech, id AS extension, description FROM devices ORDER BY CAST(extension AS SIGNED)",
                TRUE);
        }
		*/
		        $recordset = $this->_db->fetchTable(
                "SELECT dial AS channel, tech, id AS extension, description FROM devices ORDER BY CAST(extension AS SIGNED)",
                TRUE);

        if (is_array($recordset)) foreach ($recordset as $tupla) {
        	$phonestate = array(
                'channel'           =>  $tupla['channel'],
                'tech'              =>  $tupla['tech'],
                'extension'         =>  $tupla['extension'],
                'description'       =>  $tupla['description'],
                'current_area'      =>  'Extension',    // <-- puede cambiar en _loadAreaAssignments()

                'mailbox'           =>  $tupla['extension'].'@default',
                'UrgMessages'       =>  0,
                'NewMessages'       =>  0,
                'OldMessages'       =>  0,

                'ip'                =>  NULL,
                'registered'        =>  FALSE,
                'ip_source'         =>  NULL,
                'contacts'          =>  array(),
                'contact_count'     =>  0,
                'contact_ips'       =>  array(),
                'contacts_known'    =>  FALSE,
                'contact_details_known' => FALSE,
                'selected_contact_id' => NULL,
                'reachability'      =>  NULL,
                'transport'         =>  NULL,
                'active'           =>  array(),
            );
            
            $this->_internalState['phones'][$tupla['channel']] = $phonestate;
        }

        // Fetch mailbox counts in bounded batches, not one network round trip
        // per extension. AMI events received meanwhile stay queued.
        $mailboxes = array();
        foreach ($this->_internalState['phones'] as $phone) $mailboxes[] = $phone['mailbox'];
        $counts = $this->_ami->MailboxCounts($mailboxes, $this->_actionid);
        if ($counts === FALSE) {
            $this->_errMsg = 'AMI connection lost or timed out while loading voicemail counts.';
            return FALSE;
        }
        foreach ($this->_internalState['phones'] as $channel => $phone) {
            $r = isset($counts[$phone['mailbox']]) ? $counts[$phone['mailbox']] : array();
            if (isset($r['Response']) && $r['Response'] == 'Success') {
                foreach (array('UrgMessages', 'NewMessages', 'OldMessages') as $k)
                    if (isset($r[$k])) $this->_internalState['phones'][$channel][$k] = (int)$r[$k];
            }
        }

        // Leer y clasificar todas las colas conocidas
		//VOIPIRAN
/*
        if ($user !== "admin") {
            $recordset = $this->_db->fetchTable(
            "SELECT queues_config.extension AS extension, queues_config.descr AS description
            FROM queues_config
            INNER JOIN pymecall_panel_acl ON queues_config.extension = pymecall_panel_acl.queue WHERE pymecall_panel_acl.user = '$user'
            ORDER BY CAST(queues_config.extension AS SIGNED)",
            TRUE
        );
        }
        else {
            $recordset = $this->_db->fetchTable(
                "SELECT extension, descr AS description FROM queues_config ORDER BY extension",
                TRUE);
        }
		*/
		  $recordset = $this->_db->fetchTable(
          "SELECT extension, descr AS description FROM queues_config ORDER BY extension",
          TRUE);

        if (is_array($recordset)) foreach ($recordset as $tupla) {
        	$this->_internalState['queues'][$tupla['extension']] = array(
                'extension'     =>  $tupla['extension'],
                'description'   =>  $tupla['description'],
                'members'       =>  array(),
                'memberRefresh' =>  array(),
                'Completed'     =>  0,
                'Abandoned'     =>  0,
                'callers'       =>  array(),
            );
        }
        
        // Leer y clasificar todas las conferencias Meetme conocidas
        $recordset = $this->_db->fetchTable(
            'SELECT exten AS extension, description FROM meetme ORDER BY exten',
            TRUE);
        if (is_array($recordset)) foreach ($recordset as $tupla) {
            $this->_internalState['conferences'][$tupla['extension']] = array(
                'extension'     =>  $tupla['extension'],
                'description'   =>  $tupla['description'],
                'callers'       =>  array(),
            );
        }
        
        // Generar todas las extensiones disponibles para parqueo de llamadas
        $parkpos = NULL; $numslots = 0;
        $tupla = $this->_db->getFirstRowQuery('SHOW TABLES LIKE "parkplus"');
        if (count($tupla)) {
        	// FreePBX 2.11 o superior
            $tupla = $this->_db->getFirstRowQuery(
                'SELECT parkpos, numslots FROM parkplus ORDER BY id LIMIT 0,1',
                TRUE);
            if (is_array($tupla)) {
            	$parkpos = $tupla['parkpos'];
                $numslots = (int)$tupla['numslots'];
            }
        } else {
            // FreePBX 2.8
            $recordset = $this->_db->fetchTable(
                'SELECT keyword, data FROM parkinglot',
                TRUE);
            if (is_array($recordset)) foreach ($recordset as $tupla) {
            	if ($tupla['keyword'] == 'parkext') $parkpos = $tupla['data'] + 1;
                if ($tupla['keyword'] == 'numslots') $numslots = (int)$tupla['data'];
            }
        }
        if (!is_null($parkpos)) for ($i = 0; $i < $numslots; $i++) {
            $k = $parkpos + $i;
        	$this->_internalState['parkinglots'][$k] = array(
                'extension'     =>  $k,
                'Channel'       =>  NULL,
                'Since'         =>  NULL,
                'Timeout'       =>  NULL,
            );
        }
        
        // Leer y clasificar todas las troncales distintas de DAHDI
        // FIXME: trunks.disabled está en 'off' para troncales desactivadas
        $trunks = getTrunks($this->_db);
        if (is_array($trunks)) foreach ($trunks as $t) {
        	$trunk = $t[1];
            
            if (strpos($trunk, 'DAHDI/') !== 0) {
                $regs = NULL;
                $tech = '';
                if (preg_match('|^(\w+)/|', $trunk, $regs))
                    $tech = $regs[1];
                $this->_internalState['iptrunks'][$trunk] = array(
                    'channel'           =>  $trunk,
                    'tech'              =>  $tech,

                    'ip'            =>  NULL,
                    'registered'    =>  FALSE,
                    'active'       =>  array(),
                );
            }
        }
        
        /* Mostrar todos los canales DAHDI disponibles. Para cada canal, se 
         * clasificará dentro de su span correspondiente. */
        $r = $this->_ami->Command('dahdi show channels');
        if (isset($r['data'])) foreach (explode("\n", $r['data']) as $s) {
        	$regs = NULL;
            if (preg_match('/^\s*(\d+)/', $s, $regs)) {
            	$chan = (int)$regs[1];
                $r = $this->_ami->Command('dahdi show channel '.$chan);
                if (isset($r['data'])) foreach (explode("\n", $r['data']) as $l) {
                    if (preg_match('/^Span: (\d+)/', $l, $regs)) {
                    	$span = (int)$regs[1];
                        $this->_internalState['dahdi']['chan2span'][$chan] = $span;
                        if (!isset($this->_internalState['dahdi']['spans'][$span])) {
                            $this->_internalState['dahdi']['spans'][$span] = array(
                                'active'    => array(), // Conexiones conectadas no clasificadas en canal
                                'chan'      => array(), // Conexión conectada al canal específico
                            );
                        }
                        $this->_internalState['dahdi']['spans'][$span]['chan'][$chan] = array(
                            'active'    =>  array(),
                            'Alarm'     =>  'No Alarm'
                        );
                    }
                }
            }
        }
        return TRUE;
    }
    
    private function _loadAreaAssignments()
    {
    	/* Se carga el área a la cual va cada extensión. Debe notarse que debido
         * a compatibilidad con la implementación anterior, la asociación es
         * con la EXTENSIÓN de la cuenta, no con la cuenta misma. Esto debe de
         * modificarse cuando se porte esto a Issabel 3. */
        $sqlAreaExt =
            'SELECT item_box.id_device, area.name FROM item_box, area '.
            'WHERE item_box.id_area = area.id';
        $recordset = $this->_dbConfig->fetchTable($sqlAreaExt, TRUE);
        $map = array();
        if (is_array($recordset)) foreach ($recordset as $tupla) {
        	$map[$tupla['id_device']] = $tupla['name'];
        }
        
        // Cambiar de área las extensiones según sea necesario
        foreach (array_keys($this->_internalState['phones']) as $k) {
        	if (isset($this->_internalState['phones'][$k]['extension']) &&
                isset($map[$this->_internalState['phones'][$k]['extension']])) {
                $this->_internalState['phones'][$k]['current_area'] =
                    $map[$this->_internalState['phones'][$k]['extension']];
            }
        }
        
        // TODO: cargar colores y dimensiones de las áreas
    }
    
    private function _updateStatusFromAsterisk()
    {
        $this->_enumsInProgress = 0;
        $this->_endpointContactFallback = $this->_endpointAors = $this->_contactListRows = array();
        $this->_contactListKnown = $this->_contactListPending = FALSE;
        $this->_contactListDeadline = NULL;
        foreach (array('phones','iptrunks') as $type) foreach ($this->_internalState[$type] as &$endpoint) {
            mytelApplyContactSnapshot($endpoint, array(), FALSE, FALSE, FALSE, NULL);
            $endpoint['device_state'] = NULL;
            $endpoint['registration_basis'] = NULL;
        }
        unset($endpoint);
        $technologies = array();
        foreach (array('phones', 'iptrunks') as $type)
            foreach ($this->_internalState[$type] as $item)
                if (isset($item['tech'])) $technologies[strtoupper($item['tech'])] = TRUE;
        // Actualiza información de extensions y troncales SIP
        if (isset($technologies['SIP'])) {
            $r = $this->_ami->SIPPeers($this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;
        }
        
        // Actualiza información de extensions y troncales PJSIP
        if (isset($technologies['PJSIP'])) {
            $r = $this->_ami->PJSIPShowEndpoints($this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;

        }

        // Actualiza información de extensions y troncales IAX2
        if (isset($technologies['IAX2']) || isset($technologies['IAX'])) {
            $r = $this->_ami->IAXpeerlist($this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;
        }

        // Obtener la información de todos los canales activos
        $r = $this->_ami->Status(NULL, $this->_actionid);
        if (!isset($r['Response']) || $r['Response'] != 'Success') {
            $this->_errMsg = 'Unable to read the current channel snapshot from Asterisk.';
            return FALSE;
        }
        $this->_enumsInProgress++;

        // Obtener la información de todas las colas activas
        $r = $this->_ami->QueueStatus($this->_actionid);
        if (isset($r['Response']) && $r['Response'] == 'Success') {
            $this->_enumsInProgress++;
        } elseif (count($this->_internalState['queues'])) {
            $this->_errMsg = 'Unable to read the current queue snapshot from Asterisk.';
            return FALSE;
        }

        // Obtener la información de todas las conferencias activas
        if (count($this->_internalState['conferences'])) {
            $r = $this->_ami->MeetmeList(NULL, $this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;
        }
 
        // Optional runtime parking metadata. Unsupported servers keep controls unavailable.
        if (method_exists($this->_ami, 'Parkinglots')) {
            $r = $this->_ami->Parkinglots($this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;
        }

        // Obtener la información de todas las llamadas parqueadas
        if (count($this->_internalState['parkinglots']) || method_exists($this->_ami, 'Parkinglots')) {
            $r = $this->_ami->ParkedCalls($this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;
        }
                
        // Obtener la información de todos los canales DAHDI
        if (count($this->_internalState['dahdi']['spans'])) {
            $r = $this->_ami->DAHDIShowChannels(NULL, $this->_actionid);
            if (isset($r['Response']) && $r['Response'] == 'Success') $this->_enumsInProgress++;
        }
        if (is_null($this->_ami->socket)) {
            $this->_errMsg = 'AMI connection lost while requesting the PBX snapshot.';
            return FALSE;
        }
        $deadline = is_null($this->_snapshotDeadline) ? microtime(TRUE) + 5 : $this->_snapshotDeadline;
        while ($this->_enumsInProgress > 0) {
            if (microtime(TRUE) >= $deadline) {
                $this->_errMsg = 'PBX snapshot timed out before enumeration completed.';
                return FALSE;
            }
            if (!$this->waitForEvents()) {
                $this->_errMsg = 'AMI connection lost while loading the PBX snapshot.';
                return FALSE;
            }
        }
        if ($this->_snapshotOnly && isset($technologies['PJSIP']) && method_exists($this->_ami, 'PJSIPShowContacts'))
            $this->_collectContactDetails();
        $this->_finalizeContactSnapshots();
        return TRUE;
    }
    
    /**************************************************************************/
    
    // Procedimiento que intenta extraer la troncal asociada al canal indicado
    private function _chan2trunk($ch)
    {
    	$regs = NULL;
        if (preg_match('|^((.+/.+?)(@\S+)?-[[:xdigit:]]+)(<ZOMBIE>)?(<MASQ>)?(;\d+)?$|', $ch, $regs))
            return $regs[2];
        else return $ch;
    }
    
    // Procedimiento que intenta devolver un canal sin <ZOMBIE>
    private function _realchan($ch)
    {
        $regs = NULL;
        if (preg_match('|^((.+/.+?)(@\S+)?-[[:xdigit:]]+)(<ZOMBIE>)?(<MASQ>)?(;\d+)?$|', $ch, $regs))
            return $regs[1];
        else return $ch;
    }
    
    // Evento que contiene información sobre enumeración de PJSIP Endpoints
    function msg_EndpointList($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if ($this->_enumsInProgress <= 0 || !isset($params['ActionID'], $params['ObjectName']) ||
            $params['ActionID'] != $this->_actionid) return;
        $channel = 'PJSIP/' . $params['ObjectName'];
        $type = isset($this->_internalState['phones'][$channel]) ? 'phones' : 'iptrunks';
        if (!isset($this->_internalState[$type][$channel])) return;
        $objinfo =& $this->_internalState[$type][$channel];
        $state = isset($params['DeviceState']) ? strtolower(str_replace(array(' ', '_', '+'), '', $params['DeviceState'])) : '';
        $stateReady = in_array($state, array('notinuse', 'inuse', 'busy', 'ringing', 'ringinuse', 'onhold'), TRUE);
        $hasContacts = array_key_exists('Contacts', $params) && is_string($params['Contacts']);
        $contacts = $hasContacts ? mytelBasicContactList($params['Contacts']) : array();
        $this->_endpointContactFallback[$channel] = array('contacts'=>$contacts, 'known'=>$hasContacts);
        $this->_endpointAors[$channel] = isset($params['Aor']) && is_string($params['Aor']) ?
            array_values(array_filter(array_map('trim', explode(',', $params['Aor'])), 'strlen')) : array();
        $objinfo['registered'] = $stateReady;
        $objinfo['device_state'] = $this->_filterUnknown($params, 'DeviceState');
        $objinfo['registration_basis'] = 'device-state';
        mytelApplyContactSnapshot($objinfo, $contacts, $hasContacts, FALSE, $type === 'phones', 'pjsip-endpoint-contact-uri');
    }

    // Evento que contiene información sobre enumeración de SIPPeers, IAXpeerlist
    function msg_PeerEntry($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if ($this->_enumsInProgress <= 0 || !isset($params['ActionID'], $params['ObjectName']) || $params['ActionID'] !== $this->_actionid) return;
        $tech = isset($params['Channeltype']) ? $params['Channeltype'] : (isset($params['ChannelType']) ? $params['ChannelType'] : '');
        if (!is_string($tech)) return;
        $tech = strtoupper($tech); if ($tech === 'IAX') $tech = 'IAX2';
        $channel = $tech . '/' . $params['ObjectName'];
        $type = isset($this->_internalState['phones'][$channel]) ? 'phones' : 'iptrunks';
        if (!isset($this->_internalState[$type][$channel])) return;
        $endpoint =& $this->_internalState[$type][$channel];
        if ($tech === 'SIP') mytelApplySipPeerSnapshot($endpoint, $params);
        else {
            // Preserve existing IAX registration interpretation; this feature
            // adds observed SIP/PJSIP contact metadata only.
            $status = isset($params['Status']) && is_string($params['Status']) ? $params['Status'] : '';
            $endpoint['registered'] = strpos($status, 'OK') === 0;
            $endpoint['ip'] = $endpoint['registered'] && isset($params['IPaddress']) ? mytelContactAddress($params['IPaddress']) : NULL;
            $endpoint['device_state'] = $status === '' ? NULL : $status;
            $endpoint['registration_basis'] = 'peer-status';
        }
    }

    private function _collectContactDetails()
    {
        // Core data is already complete. A failed optional ACK/list can close
        // this connection without turning a healthy live snapshot into failure.
        // Legacy SSE skips optional details so its long-lived stream is intact.
        $overall = is_numeric($this->_snapshotDeadline) ? (float)$this->_snapshotDeadline : microtime(TRUE)+5;
        $this->_contactListDeadline = min($overall, microtime(TRUE)+1.0);
        if (microtime(TRUE) >= $this->_contactListDeadline) return;
        $this->_contactListActionId = $this->_actionid . '-contacts';
        $this->_contactListPending = TRUE;
        $started = FALSE;
        try {
            $this->_ami->setDeadline($this->_contactListDeadline);
            $response = $this->_ami->PJSIPShowContacts($this->_contactListActionId);
            if (!is_array($response) || !isset($response['Response']) || $response['Response'] !== 'Success') {
                $this->_contactListKnown = isset($response['Response'], $response['Message']) &&
                    $response['Response'] === 'Error' && trim($response['Message']) === 'No Contacts found';
                return;
            }
            $started = TRUE;
            while ($this->_contactListPending && !is_null($this->_ami->socket) && microtime(TRUE) < $this->_contactListDeadline) {
                if (!$this->_ami->procesarPaquetes())
                    $this->_ami->procesarActividad(min(0.05,max(0,$this->_contactListDeadline-microtime(TRUE))));
            }
        } catch (Throwable $error) {
            $this->_contactListKnown = FALSE;
        } finally {
            if (!$this->_contactListKnown) {
                $this->_contactListRows = array();
                // An incomplete event list may still have frames in flight.
                // This snapshot owns the connection; close without another
                // command instead of allowing Logoff to wait past the cutoff.
                if ($started && !is_null($this->_ami->socket)) $this->_ami->disconnect(TRUE);
            }
            $this->_contactListPending = FALSE;
            $this->_ami->setDeadline(is_numeric($this->_snapshotDeadline) ? $this->_snapshotDeadline : NULL);
        }
    }

    function msg_ContactList($sEvent, $params, $sServer, $iPort)
    {
        if (!$this->_contactListPending || !isset($params['ActionID']) || $params['ActionID'] !== $this->_contactListActionId) return;
        if (count($this->_contactListRows) >= 10000) { $this->_contactListPending = FALSE; $this->_contactListRows = array(); return; }
        $this->_contactListRows[] = $params;
    }

    function msg_ContactListComplete($sEvent, $params, $sServer, $iPort)
    {
        if (!$this->_contactListPending || !isset($params['ActionID']) || $params['ActionID'] !== $this->_contactListActionId) return;
        $this->_contactListKnown = TRUE;
        $this->_contactListPending = FALSE;
    }

    private function _finalizeContactSnapshots()
    {
        $byAor = $detailed = array();
        foreach ($this->_endpointAors as $channel=>$aors) foreach ($aors as $aor) $byAor[$aor][] = $channel;
        foreach ($this->_contactListRows as $row) {
            $owner = isset($row['Endpoint']) && is_string($row['Endpoint']) ? 'PJSIP/' . $row['Endpoint'] : NULL;
            $aor = isset($row['ObjectName']) && is_string($row['ObjectName']) ? preg_split('/;@|@@/', $row['ObjectName'], 2)[0] : NULL;
            $targets = !is_null($aor) && isset($byAor[$aor]) ? $byAor[$aor] : (!is_null($owner) ? array($owner) : array());
            $contact = mytelNormalizeContact($row, time());
            if (is_null($contact)) continue;
            foreach ($targets as $channel) $detailed[$channel][] = $contact;
        }
        foreach ($this->_endpointContactFallback as $channel=>$fallback) {
            $type = isset($this->_internalState['phones'][$channel]) ? 'phones' : 'iptrunks';
            if (!isset($this->_internalState[$type][$channel])) continue;
            $contacts = $this->_contactListKnown ? (isset($detailed[$channel]) ? $detailed[$channel] : array()) : $fallback['contacts'];
            mytelApplyContactSnapshot($this->_internalState[$type][$channel], $contacts,
                $this->_contactListKnown || $fallback['known'], $this->_contactListKnown, $type === 'phones',
                $this->_contactListKnown ? 'pjsip-contact-uri' : 'pjsip-endpoint-contact-uri');
        }
    }

    // Evento que termina la enumeración de PJSIPShowEndpoints
    function msg_EndpointListComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

    	if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        $this->_enumsInProgress--;
    }
    
    // Evento que termina la enumeración de SIPPeers, IAXpeerlist
    function msg_PeerlistComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

    	if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        $this->_enumsInProgress--;
    }
    
    private function _filterUnknown(&$params, $k)
    {
    	return (isset($params[$k]) && trim($params[$k]) != '' && $params[$k] != '<unknown>')
            ? $params[$k] 
            : NULL;
    }
    
    // Evento que contiene información sobre iteración de Status
    function msg_Status($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        /*
        Event: Status
        Privilege: Call
        Channel: SIP/SIPTVCABLE-0000a74f
        CallerIDNum: 026025006
        CallerIDName: 026025006
        ConnectedLineNum: <unknown>
        ConnectedLineName: <unknown>
        Accountcode: 
        ChannelState: 6
        ChannelStateDesc: Up
        Context: ext-queues
        Extension: 2000
        Priority: 9
        Seconds: 72
        Uniqueid: 1378332655.68099
        ActionID: gato
         */        
        if ($this->_enumsInProgress <= 0 || $params['ActionID'] != $this->_actionid) return;

        if (!isset($params['Channel']) || !is_string($params['Channel'])) return;
        if (!isset($params['Extension']) && isset($params['Exten'])) $params['Extension'] = $params['Exten'];
        $activeinfo = array();
        foreach (array('Channel','CallerIDNum','CallerIDName','ConnectedLineNum','ConnectedLineName',
            'EffectiveConnectedLineNum','EffectiveConnectedLineName','ChannelState','ChannelStateDesc',
            'Uniqueid','Linkedid','BridgeID','BridgedChannel','Context','Extension','Priority','Application',
            'DNID','Readformat','Writeformat','Nativeformats','Type','AccountCode') as $field)
            $activeinfo[$field] = $this->_filterUnknown($params, $field);
        $activeinfo['AppData'] = $this->_filterUnknown($params, 'Data');
        $activeinfo['Seconds'] = isset($params['Seconds']) && is_numeric($params['Seconds']) ? max(0, (int)$params['Seconds']) : NULL;
        $activeinfo['Since'] = is_null($activeinfo['Seconds']) ? NULL : time() - $activeinfo['Seconds'];
        $activeinfo['Variables'] = isset($params['Variables']) ? $params['Variables'] : array();
        $this->_liveChannels[$params['Channel']] = $activeinfo;
        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (!is_null($trunkinfo)) $trunkinfo['active'][$params['Channel']] = $activeinfo;

        // Queue membership comes exclusively from QueueStatus/QueueEntry.
        // A channel's dialplan extension does not prove it is still waiting.
    }

    private function & _identifyTrunk($channel)
    {
        $trunk = $this->_chan2trunk($channel);
        $trunkinfo = NULL;
        $regs = NULL;
        if (isset($this->_internalState['iptrunks'][$trunk]))
            $trunkinfo =& $this->_internalState['iptrunks'][$trunk];
        elseif (isset($this->_internalState['phones'][$trunk]))
            $trunkinfo =& $this->_internalState['phones'][$trunk];
        elseif (preg_match('|^DAHDI/(i?)(\d+)|', $trunk, $regs)) {
            if ($regs[1] == 'i') {
                // Canal DAHDI digital, por ahora sólo se puede identificar span
                $span = (int)$regs[2];
                if (isset($this->_internalState['dahdi']['spans'][$span]))
                    $trunkinfo =& $this->_internalState['dahdi']['spans'][$span];
                
                /* Si el canal ha sido previamente clasificado, se busca debajo 
                 * de cada canal. */
                foreach (array_keys($trunkinfo['chan']) as $chan) {
                	if (isset($trunkinfo['chan'][$chan]['active'][$channel])) {
                		$trunkinfo =& $trunkinfo['chan'][$chan];
                        break;
                	}
                }
            } else {
                // Canal DAHDI analógico
                $chan = (int)$regs[2];
                if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
                    $span = $this->_internalState['dahdi']['chan2span'][$chan];
                    if (isset($this->_internalState['dahdi']['spans'][$span]))
                        $trunkinfo =& $this->_internalState['dahdi']['spans'][$span]['chan'][$chan];
                }
            }
        }
        
        return $trunkinfo;
    }

    // Evento que termina la enumeración de Status
    function msg_StatusComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        $this->_enumsInProgress--;
    }

    function msg_QueueParams($sEvent, $params, $sServer, $iPort)
    {
        if ($this->_enumsInProgress <= 0 || !isset($params['ActionID']) ||
            $params['ActionID'] != $this->_actionid || !isset($this->_internalState['queues'][$params['Queue']])) return;
        foreach (array('Completed', 'Abandoned', 'Holdtime', 'TalkTime', 'Strategy', 'ServiceLevel', 'ServicelevelPerf', 'ServicelevelPerf2', 'Weight', 'Max', 'Calls') as $field)
            if (isset($params[$field])) $this->_internalState['queues'][$params['Queue']][$field] = is_numeric($params[$field]) ? 0 + $params[$field] : $params[$field];
    }

    // Evento que contiene información sobre iteración de QueueStatus
    function msg_QueueMember($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || $params['ActionID'] != $this->_actionid) return;

        /*
        Event: QueueMember
        Queue: 8001
        Name: Agent/9000
        Location: Agent/9000
        StateInterface: Agent/9000
        Membership: static
        Penalty: 0
        CallsTaken: 0
        LastCall: 0
        Status: 5
        Paused: 0
        ActionID: gato
         */
        if (isset($this->_internalState['queues'][$params['Queue']])) {
            $this->_internalState['queues'][$params['Queue']]['members'][] = $params['Location'];
            $this->msg_QueueMemberStatus($sEvent, $params, $sServer, $iPort);
        } 
    }

    // Evento que contiene información sobre iteración de QueueStatus
    function msg_QueueEntry($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || $params['ActionID'] != $this->_actionid) return;

        /*
        Event: QueueEntry
        Queue: 8000
        Position: 1
        Channel: SIP/1064-00000000
        Uniqueid: 1378401225.0
        CallerIDNum: 1064
        CallerIDName: Alex
        ConnectedLineNum: unknown
        ConnectedLineName: unknown
        Wait: 40
         */
        if (isset($this->_internalState['queues'][$params['Queue']])) {
            // QueueEntry is a complete snapshot record, even if Status did not
            // identify the channel (e.g. Local channels or a different Exten).
            $this->msg_Join($sEvent, $params, $sServer, $iPort);
            $c =& $this->_internalState['queues'][$params['Queue']]['callers'][$params['Channel']];
            foreach (array('Uniqueid', 'Linkedid', 'ConnectedLineNum', 'ConnectedLineName', 'ChannelStateDesc') as $field)
                $c[$field] = $this->_filterUnknown($params, $field);
            $c['Queue'] = $params['Queue'];
            $c['Wait'] = isset($params['Wait']) ? max(0, (int)$params['Wait']) : NULL;
            $c['QueueSince'] = is_null($c['Wait']) ? NULL : time() - $c['Wait'];
            if (is_null($c['Since'])) $c['Since'] = $c['QueueSince'];
        } 
    }

    function msg_QueueMemberStatus($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
        if (!isset($this->_internalState['queues'][$params['Queue']])) return;
        $interface = isset($params['Interface']) ? $params['Interface'] :
            (isset($params['Location']) ? $params['Location'] : NULL);
        if (is_null($interface)) return;
        $members =& $this->_internalState['queues'][$params['Queue']]['memberRefresh'];
        if (!is_array($members)) $members = array();
        $index = count($members);
        foreach ($members as $i => $member) {
            if ($member['Interface'] === $interface) { $index = $i; break; }
        }
        $member = isset($members[$index]) ? $members[$index] : array(
            'Interface' => $interface, 'Status' => '0', 'Paused' => NULL, 'MemberName' => $interface);
        foreach (array('Status', 'Paused', 'MemberName', 'CallsTaken', 'LastCall', 'Penalty', 'InCall', 'Membership', 'PausedReason', 'LastPause', 'StateInterface') as $field)
            if (isset($params[$field])) $member[$field] = $params[$field];
        if (isset($params['Name']) && !isset($params['MemberName'])) $member['MemberName'] = $params['Name'];
        $members[$index] = $member;
        $this->_bModified = TRUE;
    }

    function msg_QueueMemberPause($sEvent, $params, $sServer, $iPort)
    {
        $this->msg_QueueMemberStatus($sEvent, $params, $sServer, $iPort);
    }

    // Evento que termina la enumeración de QueueStatus
    function msg_QueueStatusComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        $this->_enumsInProgress--;
    }

    function msg_MeetmeList($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || $params['ActionID'] != $this->_actionid) return;

        /*
        Event: MeetmeList
        Conference: 8472
        UserNumber: 1
        CallerIDNum: 1064
        CallerIDName: Alex
        ConnectedLineNum: <unknown>
        ConnectedLineName: <no name>
        Channel: SIP/1064-00000001
        Admin: No
        Role: Talk and listen
        MarkedUser: No
        Muted: No
        Talking: Not monitored
         */
    	if (isset($this->_internalState['conferences'][$params['Conference']])) {
    		$caller = array(
                'Channel'   =>  $params['Channel'],
                'ConfSince' =>  NULL,   // No hay manera de saber desde cuándo se participa
            );
            
            // Intento de averiguar el inicio de la participación de la conferencia
            $trunkinfo =& $this->_identifyTrunk($params['Channel']);
            if (!is_null($trunkinfo)) {
            	if (isset($trunkinfo['active'][$params['Channel']])) {
                    $caller['ConfSince'] = $trunkinfo['active'][$params['Channel']]['Since'];
                }
            }
            $this->_internalState['conferences'][$params['Conference']]['callers'][$params['Channel']] = $caller;
    	}
    }

    // Evento que termina la enumeración de MeetmeList
    function msg_MeetmeListComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        $this->_enumsInProgress--;
    }

    function msg_DAHDIShowChannels($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || $params['ActionID'] != $this->_actionid) return;

        $chan = $params['DAHDIChannel'];
        if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $this->_internalState['dahdi']['spans'][$span]['chan'][$chan]['Alarm'] = $params['Alarm'];
        }
    }

    function msg_Alarm($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        $chan = $params['Channel'];
        if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $this->_internalState['dahdi']['spans'][$span]['chan'][$chan]['Alarm'] = $params['Alarm'];
            $this->_bModified = TRUE;
        }
    }

    function msg_AlarmClear($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        $chan = $params['Channel'];
        if (isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            $span = $this->_internalState['dahdi']['chan2span'][$chan];
            $this->_internalState['dahdi']['spans'][$span]['chan'][$chan]['Alarm'] = 'No Alarm';
            $this->_bModified = TRUE;
        }
    }

    // Evento que termina la enumeración de DAHDIShowChannels
    function msg_DAHDIShowChannelsComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        $this->_enumsInProgress--;
    }
    
    // Evento que avisa por qué span y canal-B pasa una llamada DAHDI
    function msg_DAHDIChannel($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

    /*
    Llamada analógica:

    DEBUG: paloControlPanelStatus::msg_Default
    retraso => 0.0089941024780273
    dahdichannel: => Array
    (
        [Event] => DAHDIChannel
        [Privilege] => call,all
        [Channel] => DAHDI/5-1
        [Uniqueid] => 1378934257.52
        [DAHDISpan] => 1
        [DAHDIChannel] => 5
        [local_timestamp_received] => 1378934257.6046
    )

    Llamada digital:

    2013-10-04 17:15:40: DEBUG: paloControlPanelStatus::_dumpevent
    retraso => 0.69087481498718
    dahdichannel: => Array
    (
        [Event] => DAHDIChannel
        [Privilege] => call,all
        [Channel] => DAHDI/i2/304-9
        [Uniqueid] => 1380924939.34
        [DAHDISpan] => 2
        [DAHDIChannel] => 32
        [local_timestamp_received] => 1380924939.7722
    )
     */

        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) {
            if ($this->_debug) file_put_contents('/tmp/debug-control_panel-events.txt',
                "Failed to identify trunk for channel {$params['Channel']}".
                print_r($trunkinfo, 1), FILE_APPEND);
            return;
        }
     
        /* Un evento DAHDIChannel puede tanto mandar un canal a un B-channel 
         * específico, como indicar que el canal queda sin asociación con un
         * B-channel. En este momento se espera que el canal esté debajo de
         * la lista 'active' del trunk. */
        if (!isset($trunkinfo['active'][$params['Channel']])) {
        	if ($this->_debug) file_put_contents('/tmp/debug-control_panel-events.txt',
                "Channel {$params['Channel']} not found under trunkinfo: ".
                print_r($trunkinfo, 1), FILE_APPEND);
            return;
        }
        $chaninfo = $trunkinfo['active'][$params['Channel']];
        unset($trunkinfo['active'][$params['Channel']]);
        unset($trunkinfo);
        $this->_bModified = TRUE;
        
        /* Para un canal, DAHDIChannel puede ser un número de canal, -1 o pseudo */
        $chan = $params['DAHDIChannel'];
        $span = $params['DAHDISpan'];
        if (ctype_digit($chan) && isset($this->_internalState['dahdi']['chan2span'][$chan])) {
            if ($span != $this->_internalState['dahdi']['chan2span'][$chan]) {
                if ($this->_debug) file_put_contents('/tmp/debug-control_panel-events.txt',
                    "Channel placed at unexpected span, going by map: event: ".
                        print_r($params, 1)."\ndahdi: ".print_r($this->_internalState['dahdi'], 1),
                    FILE_APPEND);
            }
        	$span = $this->_internalState['dahdi']['chan2span'][$chan];            
            $trunkinfo =& $this->_internalState['dahdi']['spans'][$span]['chan'][$chan];
        } elseif (isset($this->_internalState['dahdi']['spans'][$span])) {
        	$trunkinfo =& $this->_internalState['dahdi']['spans'][$span];
        } else {
            file_put_contents('/tmp/debug-control_panel-events.txt',
                "Unrecognized span (channel lost), event: ".
                    print_r($params, 1)."\ndahdi: ".print_r($this->_internalState['dahdi'], 1),
                FILE_APPEND);
        	return;
        }

        $trunkinfo['active'][$params['Channel']] = $chaninfo;
    }
    
    /* ATENCIÓN: este evento se recibe tanto al enumerar con ParkedCalls, como 
     * independientemente cuando una llamada se parquea. Para la enumeración,
     * el ActionID estará seteado.
     */
    function msg_Parkinglot($sEvent, $params, $sServer, $iPort)
    {
        if (!isset($params['ActionID'], $params['Name'], $params['StartSpace'], $params['StopSpace']) ||
            $params['ActionID'] !== $this->_actionid || !mytelValidParkingLot($params['Name'])) return;
        $start = (int)$params['StartSpace']; $end = (int)$params['StopSpace'];
        if ($start < 1 || $end < $start || $end - $start > 10000) return;
        $this->_parkingLotConfig[$params['Name']] = array('id'=>$params['Name'], 'name'=>$params['Name'],
            'context'=>NULL, 'start'=>$start, 'end'=>$end, 'timeout'=>isset($params['Timeout']) ? max(0,(int)$params['Timeout']) : NULL);
    }

    function msg_ParkinglotsComplete($sEvent, $params, $sServer, $iPort)
    {
        if ($this->_enumsInProgress <= 0 || !isset($params['ActionID']) || $params['ActionID'] !== $this->_actionid) return;
        $this->_enumsInProgress--;
    }

    function msg_ParkedCall($sEvent, $params, $sServer, $iPort)
    {
        if (isset($params['ActionID']) && $params['ActionID'] !== $this->_actionid) return;
        // Asterisk 12+ uses Parkee* and ParkingSpace; retain older Issabel events.
        foreach (array('ParkingSpace'=>'Exten','ParkeeChannel'=>'Channel','ParkeeUniqueid'=>'Uniqueid',
            'ParkingDuration'=>'Duration','ParkingTimeout'=>'Timeout','ParkeeCallerIDNum'=>'CallerIDNum',
            'ParkeeCallerIDName'=>'CallerIDName') as $modern=>$legacy)
            if (!isset($params[$legacy]) && isset($params[$modern])) $params[$legacy] = $params[$modern];
        if (!isset($params['Exten'], $params['Channel']) || !is_scalar($params['Exten']) || !is_string($params['Channel'])) return;
        $duration = isset($params['Duration']) ? max(0,(int)$params['Duration']) : 0;
        $remaining = isset($params['Timeout']) ? max(0,(int)$params['Timeout']) : NULL;
        $lot = isset($params['Parkinglot']) && is_string($params['Parkinglot']) ? $params['Parkinglot'] : NULL;
        $record = array('extension'=>(string)$params['Exten'], 'Channel'=>$params['Channel'],
            'Uniqueid'=>isset($params['Uniqueid']) && is_string($params['Uniqueid']) ? $params['Uniqueid'] : NULL,
            'Parkinglot'=>$lot, 'Since'=>time()-$duration, 'Timeout'=>is_null($remaining) ? NULL : $remaining+$duration,
            'Remaining'=>$remaining, 'CallerIDNum'=>$this->_filterUnknown($params,'CallerIDNum'),
            'CallerIDName'=>$this->_filterUnknown($params,'CallerIDName'));
        $this->_parkedCalls[($lot ?: '') . ':' . $record['extension']] = $record;
        if (isset($this->_internalState['parkinglots'][$params['Exten']]))
            $this->_internalState['parkinglots'][$params['Exten']] = $record;
        $this->_bModified = TRUE;
    }

    // Evento que termina la enumeración de ParkedCalls
    function msg_ParkedCallsComplete($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if ($this->_enumsInProgress <= 0 || (isset($params['ActionID']) && $params['ActionID'] != $this->_actionid)) return;

        if (isset($params['ActionID']) && $params['ActionID'] === $this->_actionid) $this->_parkingStatusKnown = TRUE;
        $this->_enumsInProgress--;
    }

    // Evento que indica que una llamada sale de parqueo por timeout
    function msg_ParkedCallTimeOut($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
Event: ParkedCallTimeOut
Privilege: call,all
Exten: 71
Channel: SIP/1064-00000013
Parkinglot: default
CallerIDNum: 1064
CallerIDName: Alex
ConnectedLineNum: 1065
ConnectedLineName: device
UniqueID: 1380209988.23
 */
        
        if (isset($this->_internalState['parkinglots'][$params['Exten']])) {
            $parklot = &$this->_internalState['parkinglots'][$params['Exten']];
            $parklot['Channel'] = NULL;
            $parklot['Since'] = NULL;
            $parklot['Timeout'] = NULL;
            $this->_bModified = TRUE;
        }
    }

    // Evento que indica que una llamada sale de parqueo por colgado remoto
    function msg_ParkedCallGiveUp($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if (isset($this->_internalState['parkinglots'][$params['Exten']])) {
            $parklot = &$this->_internalState['parkinglots'][$params['Exten']];
            $parklot['Channel'] = NULL;
            $parklot['Since'] = NULL;
            $parklot['Timeout'] = NULL;
            $this->_bModified = TRUE;
        }
    }

    // Evento que indica que una llamada ha sido recogida del parqueo
    function msg_UnParkedCall($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if (isset($this->_internalState['parkinglots'][$params['Exten']])) {
            $parklot = &$this->_internalState['parkinglots'][$params['Exten']];
            $parklot['Channel'] = NULL;
            $parklot['Since'] = NULL;
            $parklot['Timeout'] = NULL;
            $this->_bModified = TRUE;
        }
    }

    // Newchannel anuncia la creación de un nuevo canal
    function msg_Newchannel($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => Newchannel
    [Privilege] => call,all
    [Channel] => SIP/1064-00000006
    [ChannelState] => 0
    [ChannelStateDesc] => Down
    [CallerIDNum] => 1064
    [CallerIDName] => device
    [AccountCode] => 
    [Exten] => 1099
    [Context] => from-internal
    [Uniqueid] => 1378845796.24
    [local_timestamp_received] => 1378845796.5759
 */
    	$trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) return;

        $activeinfo = array(
            'Channel'           =>  $params['Channel'],
            'CallerIDNum'       =>  $this->_filterUnknown($params, 'CallerIDNum'),
            'CallerIDName'      =>  $this->_filterUnknown($params, 'CallerIDName'),
            'Since'             =>  time(),
            'BridgedChannel'    =>  NULL,
            'ConnectedLineNum'  =>  $this->_filterUnknown($params, 'ConnectedLineNum'),
            'ConnectedLineName' =>  $this->_filterUnknown($params, 'ConnectedLineName'),
            'ChannelStateDesc'  =>  $params['ChannelStateDesc'],

            // Para llenar esto se requiere de Newexten
            'Context'           =>  NULL,
            'Extension'         =>  NULL,
            'Priority'          =>  NULL,
            'Application'       =>  NULL,
            'AppData'           =>  NULL,
        );
        $trunkinfo['active'][$params['Channel']] = $activeinfo;
        $this->_bModified = TRUE;
    }
    
    // Newexten anuncia un avance en la posición de la extensión en el contexto
    function msg_Newexten($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
newexten: => Array
(
    [Event] => Newexten
    [Privilege] => dialplan,all
    [Channel] => SIP/1064-00000001
    [Context] => from-internal
    [Extension] => 1234
    [Priority] => 1
    [Application] => Playback
    [AppData] => demo-congrats
    [Uniqueid] => 1380038460.1
    [local_timestamp_received] => 1380038460.3223
)
 */
     	/* Para reducir las modificaciones al navegador, sólo se revisarán los
         * cambios que contienen una extensión numérica */
        // Modern AMI uses Exten; older versions use Extension. Even a
        // nonnumeric dialplan step may carry a new identity or answered state.
        $this->msg_Newstate($sEvent, $params, $sServer, $iPort);
        if (!isset($params['Extension']) && isset($params['Exten']))
            $params['Extension'] = $params['Exten'];
        if (!isset($params['Extension']) ||
            !preg_match('/^[[:digit:]#*]+$/', $params['Extension'])) return;
         
        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) return;
        if (isset($trunkinfo['active'][$params['Channel']])) {
            $chaninfo =& $trunkinfo['active'][$params['Channel']];

            /* Con Asterisk16 se reciben eventos de Canal down con Exten configurado, con lo que se estropea
               la vista de callerid o connectedlinenum porque se asume llamado saliente al header Exten,
               por lo tanto ignoramos configurar Exten en el state Down  */
            if(isset($params['ChannelStateDesc'])) {
                if($params['ChannelStateDesc']<>'Down') {
                    foreach (array('Extension', /*'Context', 'Priority', 'Application', 'AppData'*/) as $p) {
                        if (isset($params[$p])) {
                            $chaninfo[$p] = $this->_filterUnknown($params, $p);
                        }
                    }
                }
            } else {
                /* Los campos a excepción de Extension se ignoran porque los cambios
                 * fluyen demasiado rápido y generan demasiados eventos. */
                foreach (array('Extension', /*'Context', 'Priority', 'Application', 'AppData'*/) as $p) {
                    if (isset($params[$p])) {
                        $chaninfo[$p] = $this->_filterUnknown($params, $p);
                    }
                }
            }
            $this->_bModified = TRUE;
        }
    }
    
    // NewCallerid anuncia que se tiene actualización de CallerID para el canal
    function msg_NewCallerid($sEvent, $params, $sServer, $iPort)
    {
        $this->msg_Newstate($sEvent, $params, $sServer, $iPort);
    }

    function msg_NewConnectedLine($sEvent, $params, $sServer, $iPort)
    {
        $this->msg_Newstate($sEvent, $params, $sServer, $iPort);
    }

    // Cambio de estado del canal, puede que tenga Connected*
    function msg_Newstate($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => Newstate
    [Privilege] => call,all
    [Channel] => IAX2/1099-4615
    [ChannelState] => 5
    [ChannelStateDesc] => Ringing
    [CallerIDNum] => 1099
    [CallerIDName] => 
    [ConnectedLineNum] => 1064
    [ConnectedLineName] => Alex
    [Uniqueid] => 1378845796.25
    [local_timestamp_received] => 1378845796.7249
 */
        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) return;

        if (isset($trunkinfo['active'][$params['Channel']])) {
            $chaninfo =& $trunkinfo['active'][$params['Channel']];
            foreach (array('CallerIDNum', 'CallerIDName', 'ConnectedLineNum',
                'ConnectedLineName', 'ChannelStateDesc') as $p)
                if (isset($params[$p])) $chaninfo[$p] = $this->_filterUnknown($params, $p);
            $this->_bModified = TRUE;
        }
    }

    function msg_BridgeDestroy($sEvent, $params, $sServer, $iPort)
    {
        $id = $params['BridgeUniqueid'];
        if (isset($this->_bridges[$id])) {
            foreach ($this->_bridges[$id] as $channel => $member)
                $this->_setBridgedChannel($channel, NULL);
            unset($this->_bridges[$id]);
        }
    }

    function msg_BridgeEnter($sEvent, $params, $sServer, $iPort)
    {
        // BridgeEnter carries the current channel state and connected identity.
        // Do not infer "Up" merely from bridging (early media can be bridged).
        $this->msg_Newstate($sEvent, $params, $sServer, $iPort);
        $id = $params['BridgeUniqueid'];
        $this->_bridges[$id][$params['Channel']] = $params;
        $this->_refreshBridgeLinks($id);
    }

    function msg_BridgeLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->msg_Newstate($sEvent, $params, $sServer, $iPort);
        $id = $params['BridgeUniqueid'];
        if (!isset($this->_bridges[$id][$params['Channel']])) return;
        unset($this->_bridges[$id][$params['Channel']]);
        $this->_setBridgedChannel($params['Channel'], NULL);
        $this->_refreshBridgeLinks($id);
    }

    private function _refreshBridgeLinks($id)
    {
        $channels = array_keys($this->_bridges[$id]);
        foreach ($channels as $index => $channel) {
            // Only a two-party bridge has an unambiguous remote channel.
            $peer = count($channels) == 2 ? $channels[1 - $index] : NULL;
            $this->_setBridgedChannel($channel, $peer);
        }
    }

    private function _setBridgedChannel($channel, $peer)
    {
        $trunkinfo =& $this->_identifyTrunk($channel);
        if (!is_null($trunkinfo) && isset($trunkinfo['active'][$channel])) {
            $trunkinfo['active'][$channel]['BridgedChannel'] = $peer;
            $this->_bModified = TRUE;
        }
    }

    function msg_Bridge($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => Bridge
    [Privilege] => call,all
    [Bridgestate] => Link
    [Bridgetype] => core
    [Channel1] => SIP/1064-00000006
    [Channel2] => IAX2/1099-4615
    [Uniqueid1] => 1378845796.24
    [Uniqueid2] => 1378845796.25
    [CallerID1] => 1064
    [CallerID2] => 1099
    [local_timestamp_received] => 1378845803.547
 */
        for ($i = 1; $i <= 2; $i++) {
        	$ch1 = 'Channel'.$i;
            $ch2 = 'Channel'.(3 - $i);
            $trunkinfo =& $this->_identifyTrunk($params[$ch1]);
            if (!is_null($trunkinfo)) {
                if (isset($trunkinfo['active'][$params[$ch1]])) {
                    $chaninfo =& $trunkinfo['active'][$params[$ch1]];
                    if ($params['Bridgestate'] == 'Link') {
                        $chaninfo['BridgedChannel'] = $params[$ch2];
                        $peerID = 'CallerID'.(3 - $i);
                        if (isset($params[$peerID]))
                            $chaninfo['ConnectedLineNum'] = $this->_filterUnknown($params, $peerID);
                    } elseif ($params['Bridgestate'] == 'Unlink') {
                        $chaninfo['BridgedChannel'] = NULL;
                    }
                    $this->_bModified = TRUE;
                }
            }
        }
    }

    function msg_Hangup($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => Hangup
    [Privilege] => call,all
    [Channel] => SIP/1064-00000006
    [Uniqueid] => 1378845796.24
    [CallerIDNum] => 1064
    [CallerIDName] => Alex
    [ConnectedLineNum] => <unknown>
    [ConnectedLineName] => <unknown>
    [AccountCode] => 
    [Cause] => 16
    [Cause-txt] => Normal Clearing
    [local_timestamp_received] => 1378848238.0673
 */
        $trunkinfo =& $this->_identifyTrunk($params['Channel']);
        if (is_null($trunkinfo)) {
            return;
        }
        
        $realchan = $this->_realchan($params['Channel']);
        if (isset($trunkinfo['active'][$realchan])) {
            unset($trunkinfo['active'][$realchan]);
            $this->_bModified = TRUE;
        } else {
        }
        
        // Verificar que se quite canal de colas y conferencias
        foreach (array_keys($this->_internalState['queues']) as $queue) {
            if (isset($this->_internalState['queues'][$queue]['callers'][$realchan])) {
                unset($this->_internalState['queues'][$queue]['callers'][$realchan]);
                $this->_bModified = TRUE;

                if ($this->_debug) file_put_contents('/tmp/debug-control_panel-events.txt',
                    "Failed to process previous Leave event on now-stale call in queue $queue\n",
                    FILE_APPEND);
            }
        }

        foreach (array_keys($this->_internalState['conferences']) as $conf) {
            if (isset($this->_internalState['conferences'][$conf]['callers'][$realchan])) {
                unset($this->_internalState['conferences'][$conf]['callers'][$realchan]);
                $this->_bModified = TRUE;

                if ($this->_debug) file_put_contents('/tmp/debug-control_panel-events.txt',
                    "Failed to process previous MeetmeLeave event on now-stale call in conference $conf\n",
                    FILE_APPEND);
            }
        }
    }

    // Mensaje que se emite si hay un nuevo mensaje de voicemail
    function msg_MessageWaiting($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

    	/*
        Event: MessageWaiting
        Mailbox: 1064@default
        Waiting: 1
        New: 2
        Old: 3 

        Event: MessageWaiting
        Privilege: call,all
        Mailbox: 1064@default
        Waiting: 1
        */
        foreach (array_keys($this->_internalState['phones']) as $trunk) {
        	if ($this->_internalState['phones'][$trunk]['mailbox'] == $params['Mailbox']) {
                if ($params['Waiting'] == '1') {
                    // TODO: no hay mensaje que actualice UrgMessages
                    if (isset($params['New']))
                        $this->_internalState['phones'][$trunk]['NewMessages'] = (int)$params['New'];
                    if (isset($params['Old']))
                        $this->_internalState['phones'][$trunk]['OldMessages'] = (int)$params['Old'];
                } else {
                	$this->_internalState['phones'][$trunk]['NewMessages'] = 0;
                    $this->_internalState['phones'][$trunk]['OldMessages'] = 0;
                }
                $this->_bModified = TRUE;
        		break;
        	}
        }
    }

    // Mensaje que se emite en actualización de estado de registro de SIP
    function msg_PeerStatus($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
peerstatus: => Array
(
    [Event] => PeerStatus
    [Privilege] => system,all
    [ChannelType] => SIP
    [Peer] => SIP/1064
    [PeerStatus] => Registered
    [Address] => 192.168.0.11:5060
    [local_timestamp_received] => 1381368086.7617
)
2013-10-09 20:21:26: DEBUG: paloControlPanelStatus::_dumpevent
retraso => 0.022648811340332
peerstatus: => Array
(
    [Event] => PeerStatus
    [Privilege] => system,all
    [ChannelType] => SIP
    [Peer] => SIP/1064
    [PeerStatus] => Reachable
    [Time] => 19
    [local_timestamp_received] => 1381368086.7768
)
 */
        $trunkinfo =& $this->_identifyTrunk($params['Peer']);
        if (!is_null($trunkinfo)) {
            $regs = NULL;
            $trunkinfo['registered'] = in_array($params['PeerStatus'], array('Registered', 'Reachable'));
            if (!$trunkinfo['registered']) {
            	$trunkinfo['ip'] = NULL;
            } elseif (isset($params['Address']) && preg_match('/^(.+):\d+$/', $params['Address'], $regs)) {
            	$trunkinfo['ip'] = $regs[1];
            }
            $this->_bModified = TRUE;
        }
    }

    function msg_QueueCallerJoin($sEvent, $params, $sServer, $iPort)
    {
        $this->msg_Join($sEvent, $params, $sServer, $iPort);
    }

    function msg_QueueCallerLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->msg_Leave($sEvent, $params, $sServer, $iPort);
    }

    // Mensaje que se emite al entrar una llamada a una cola
    function msg_Join($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => Join
    [Privilege] => call,all
    [Channel] => SIP/516-0000b4e5
    [CallerIDNum] => 516
    [CallerIDName] => Carlos Freire
    [ConnectedLineNum] => unknown
    [ConnectedLineName] => unknown
    [Queue] => 2000
    [Position] => 2
    [Count] => 2
    [Uniqueid] => 1378926036.75603
    [local_timestamp_received] => 1378926090.1298
 */
        if (isset($this->_internalState['queues'][$params['Queue']])) {
            $c = array(
                'Channel'       =>  $params['Channel'],
                'CallerIDNum'   =>  $this->_filterUnknown($params, 'CallerIDNum'),
                'CallerIDName'  =>  $this->_filterUnknown($params, 'CallerIDName'),
                'Since'         =>  NULL,
                'Position'      =>  (int)$params['Position'],
                'QueueSince'    =>  time(),
            );
            $trunkinfo =& $this->_identifyTrunk($params['Channel']);
            if (!is_null($trunkinfo)) {
                /*
            	if (isset($trunkinfo['Since'])) {
            		$c['Since'] = $trunkinfo['Since'];
            	}
                */
                if (isset($trunkinfo['active'][$params['Channel']])) {
                	$c['Since'] = $trunkinfo['active'][$params['Channel']]['Since'];
                }
            }
            $this->_internalState['queues'][$params['Queue']]['callers'][$params['Channel']] = $c;
            $this->_bModified = TRUE;
        } 
    }

    // Mensaje que se emite al salir una llamada de la cola
    function msg_Leave($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => Leave
    [Privilege] => call,all
    [Channel] => SIP/516-0000b4e5
    [Queue] => 2000
    [Count] => 1
    [Position] => 2
    [Uniqueid] => 1378926036.75603
    [local_timestamp_received] => 1378926091.3016
 */
        if (isset($this->_internalState['queues'][$params['Queue']])) {
            $realchan = $this->_realchan($params['Channel']);
            if (isset($this->_internalState['queues'][$params['Queue']]['callers'][$realchan])) {
            	unset($this->_internalState['queues'][$params['Queue']]['callers'][$realchan]);
                $this->_bModified = TRUE;
            } else {
            }
        }
    }

    // Mensaje que se emite al agregar un agente a una cola
    function msg_QueueMemberAdded($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if (!isset($params['Location']) && isset($params['Interface'])) $params['Location'] = $params['Interface'];
        if (!isset($params['Location'])) return;
        if (isset($this->_internalState['queues'][$params['Queue']])) {
            $this->msg_QueueMemberStatus($sEvent, $params, $sServer, $iPort);
            if (!in_array($params['Location'], $this->_internalState['queues'][$params['Queue']]['members'])) {
            	$this->_internalState['queues'][$params['Queue']]['members'][] = $params['Location'];
                $this->_bModified = TRUE;
            }
        }
    }

    // Mensaje que se emite al quitar un agente de una cola
    function msg_QueueMemberRemoved($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

        if (!isset($params['Location']) && isset($params['Interface'])) $params['Location'] = $params['Interface'];
        if (!isset($params['Location'])) return;
        if (isset($this->_internalState['queues'][$params['Queue']])) {
            $members =& $this->_internalState['queues'][$params['Queue']]['memberRefresh'];
            foreach ($members as $index => $member) {
                if ($member['Interface'] === $params['Location']) {
                    array_splice($members, $index, 1);
                    $this->_bModified = TRUE;
                    break;
                }
            }
            $k = array_search($params['Location'], $this->_internalState['queues'][$params['Queue']]['members']);
            if ($k !== FALSE) {
            	array_splice($this->_internalState['queues'][$params['Queue']]['members'], $k, 1);
                $this->_bModified = TRUE;
            }
        }
    }

    function msg_ConfbridgeLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
/*
    [Event] => ConfbridgeLeave
    [Privilege] => call,all
    [Conference] => 700
    [BridgeUniqueid] => 3f2064bf-dd48-48f7-9ecb-a839153c0960
    [BridgeType] => base
    [BridgeTechnology] => softmix
    [BridgeCreator] => ConfBridge
    [BridgeName] => 700
    [BridgeNumChannels] => 3
    [BridgeVideoSourceMode] => none
    [Channel] => SIP/202-0000005c
    [ChannelState] => 6
    [ChannelStateDesc] => Up
    [CallerIDNum] => 202
    [CallerIDName] => Armando Garabano
    [ConnectedLineNum] => <unknown>
    [ConnectedLineName] => <unknown>
    [Language] => es
    [AccountCode] => Saliente
    [Context] => from-internal
    [Exten] => STARTMEETME
    [Priority] => 4
    [Uniqueid] => 1617916152.753
    [Linkedid] => 1617916152.753
    [ChanVariable] => DIALERVAR=
    [Admin] => No
    [local_timestamp_received] => 1617916170.2488

*/

        $newparam = array();
        $newparam['Event']             = 'MeetmeLeave';
        $newparam['Channel']           = isset($params['Channel']) ? $params['Channel'] : NULL;
        $newparam['Uniqueid']          = isset($params['Uniqueid']) ? $params['Uniqueid'] : NULL;
        $newparam['Meetme']            = isset($params['BridgeName']) ? $params['BridgeName'] : NULL;
        $newparam['Usernum']           = isset($params['BridgeNumChannels']) ? $params['BridgeNumChannels'] : NULL;
        $newparam['CallerIDNum']       = isset($params['CallerIDNum']) ? $params['CallerIDNum'] : NULL;
        $newparam['CallerIDName']      = isset($params['CallerIDName']) ? $params['CallerIDName'] : NULL;
        $newparam['ConnectedLineNum']  = isset($params['CallerIDNum']) ? $params['CallerIDNum'] : NULL;
        $newparam['ConnectedLineName'] = isset($params['CallerIDName']) ? $params['CallerIDName'] : NULL;

        $this->msg_MeetmeLeave('MeetmeLeave', $newparam, $sServer, $iPort);

    }


    function msg_ConfbridgeJoin($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);
 /*
    [Event] => ConfbridgeJoin
    [Privilege] => call,all
    [Conference] => 700
    [BridgeUniqueid] => 06b0a074-fe57-4760-9d83-c848b99c2518
    [BridgeType] => base
    [BridgeTechnology] => softmix
    [BridgeCreator] => ConfBridge
    [BridgeName] => 700
    [BridgeNumChannels] => 3
    [BridgeVideoSourceMode] => none
    [Channel] => SIP/202-0000005b
    [ChannelState] => 6
    [ChannelStateDesc] => Up
    [CallerIDNum] => 202
    [CallerIDName] => Armando Garabano
    [ConnectedLineNum] => <unknown>
    [ConnectedLineName] => <unknown>
    [Language] => es
    [AccountCode] => Saliente
    [Context] => from-internal
    [Exten] => STARTMEETME
    [Priority] => 4
    [Uniqueid] => 1617915621.741
    [Linkedid] => 1617915621.741
    [ChanVariable] => DIALERVAR=
    [Admin] => No
    [Muted] => No
    [local_timestamp_received] => 1617915626.284
 */
        $newparam = array();
        $newparam['Event']             = 'MeetmeJoin';
        $newparam['Channel']           = isset($params['Channel']) ? $params['Channel'] : NULL;
        $newparam['Uniqueid']          = isset($params['Uniqueid']) ? $params['Uniqueid'] : NULL;
        $newparam['Meetme']            = isset($params['BridgeName']) ? $params['BridgeName'] : NULL;
        $newparam['Usernum']           = isset($params['BridgeNumChannels']) ? $params['BridgeNumChannels'] : NULL;
        $newparam['CallerIDNum']       = isset($params['CallerIDNum']) ? $params['CallerIDNum'] : NULL;
        $newparam['CallerIDName']      = isset($params['CallerIDName']) ? $params['CallerIDName'] : NULL;
        $newparam['ConnectedLineNum']  = isset($params['CallerIDNum']) ? $params['CallerIDNum'] : NULL;
        $newparam['ConnectedLineName'] = isset($params['CallerIDName']) ? $params['CallerIDName'] : NULL;

        $this->msg_MeetmeJoin('MeetmeJoin', $newparam, $sServer, $iPort);

    }

    function msg_MeetmeJoin($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => MeetmeJoin
    [Privilege] => call,all
    [Channel] => SIP/1064-00000003
    [Uniqueid] => 1378935337.4
    [Meetme] => 8472
    [Usernum] => 1
    [CallerIDnum] => 1064
    [CallerIDname] => Alex
    [ConnectedLineNum] => <unknown>
    [ConnectedLineName] => <unknown>
    [local_timestamp_received] => 1378935342.3985
 */    	
        if (isset($this->_internalState['conferences'][$params['Meetme']])) {
            $caller = array(
                'Channel'   =>  $params['Channel'],
                'CallerIDNum'   =>  $params['CallerIDNum'],
                'CallerIDName'  =>  $params['CallerIDName'],
                'ConfSince' =>  time(),
            );
            $this->_internalState['conferences'][$params['Meetme']]['callers'][$params['Channel']] = $caller;
            $this->_bModified = TRUE;
        }
    }
    
    function msg_MeetmeLeave($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

/*
    [Event] => MeetmeLeave
    [Privilege] => call,all
    [Channel] => SIP/1064-00000003
    [Uniqueid] => 1378935337.4
    [Meetme] => 8472
    [Usernum] => 1
    [CallerIDNum] => 1064
    [CallerIDName] => Alex
    [ConnectedLineNum] => <unknown>
    [ConnectedLineName] => <unknown>
    [Duration] => 22
    [local_timestamp_received] => 1378935360.6809
 */    	
        if (isset($this->_internalState['conferences'][$params['Meetme']])) {
            $realchan = $this->_realchan($params['Channel']);
            if (isset($this->_internalState['conferences'][$params['Meetme']]['callers'][$realchan])) {
                unset($this->_internalState['conferences'][$params['Meetme']]['callers'][$realchan]);
                $this->_bModified = TRUE;
            }
        }
    }
    
    /* Los siguientes eventos están aquí sólo para ser ignorados */
    function msg_Default($sEvent, $params, $sServer, $iPort)
    {
        $this->_dumpevent($sEvent, $params);

    }

    private function _dumpevent($sEvent, $params)
    {
        if ($this->_debug) {
            $s = date('Y-m-d H:i:s').': DEBUG: '.__METHOD__.
                "\nretraso => ".(microtime(TRUE) - $params['local_timestamp_received']).
                "\n$sEvent: => ".print_r($params, TRUE)
                ;
            file_put_contents('/tmp/debug-control_panel-events.txt', $s, FILE_APPEND);
        }
    }
/*
    function msg_Dial($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_RTCPSent($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_RTCPReceived($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_VarSet($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_JitterBufStats($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_Registry($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_Cdr($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_ExtensionStatus($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_ChannelUpdate($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_MusicOnHold($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_HangupRequest($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_SoftHangupRequest($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_DTMF($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_NewAccountCode($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    function msg_Hold($sEvent, $params, $sServer, $iPort) {$this->_minevent($sEvent);}
    
    private function _minevent($sEvent)
    {
        $s = date('Y-m-d H:i:s')." $sEvent\n";
        file_put_contents('/tmp/debug-control_panel-events.txt', $s, FILE_APPEND);
    }
*/
    function shutdown()
    {
        if (!is_null($this->_ami)) $this->_ami->disconnect(TRUE);
        if (!is_null($this->_db)) $this->_db->disconnect();
        if (!is_null($this->_dbConfig)) $this->_dbConfig->disconnect();
    }
}
?>
