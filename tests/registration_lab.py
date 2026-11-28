"""Opt-in real Asterisk 20 PJSIP registration acceptance (Linux, root).

Usage: python3 tests/registration_lab.py --libs /absolute/module/libs --report /private/report.json
Creates a separate temporary engine with loopback-only random SIP/AMI ports and
synthetic credentials. No production configuration, database or calls are used.
"""
import argparse
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import secrets
import socket
import subprocess
import tempfile
import time
import uuid


class Manager:
    def __init__(self, port, secret):
        self.sock = socket.create_connection(('127.0.0.1', port), 3)
        self.sock.settimeout(5)
        self.stream = self.sock.makefile('rb')
        if not self.stream.readline().startswith(b'Asterisk Call Manager'):
            raise RuntimeError('Unexpected isolated AMI greeting')
        self.action('Login', Username='registration-lab', Secret=secret, Events='off')

    def action(self, name, complete=None, **fields):
        ident = uuid.uuid4().hex
        fields.update(Action=name, ActionID=ident)
        self.sock.sendall((''.join('%s: %s\r\n' % item for item in fields.items())+'\r\n').encode())
        records = []
        while True:
            frame = {}
            while True:
                line = self.stream.readline()
                if not line:
                    raise RuntimeError('Isolated AMI socket closed')
                line = line.decode(errors='replace').rstrip('\r\n')
                if not line:
                    break
                if ': ' in line:
                    key, value = line.split(': ', 1)
                    frame[key] = value
            if frame.get('ActionID') != ident:
                continue
            if frame.get('Response') == 'Error':
                raise RuntimeError('%s failed: %s' % (name, frame.get('Message', 'unknown')))
            if complete:
                if frame.get('Event') == complete:
                    return records
                if frame.get('Event'):
                    records.append(frame)
            elif frame.get('Response'):
                return frame

    def close(self):
        self.stream.close()
        self.sock.close()


class RegistrarClient:
    def __init__(self, number, source, port, password, advertised=None, via=None):
        self.number, self.password = number, password
        self.sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.sock.bind((source, 0))
        self.sock.settimeout(3)
        self.source, self.port = source, self.sock.getsockname()[1]
        self.target = ('127.0.0.1', port)
        self.uri = 'sip:127.0.0.1:%d' % port
        self.advertised, self.via = advertised or source, via or source
        self.callid, self.tag = uuid.uuid4().hex+'@loopback', uuid.uuid4().hex
        self.sequence = 0

    def request(self, expires, authorization=''):
        self.sequence += 1
        message = ('REGISTER %s SIP/2.0\r\nVia: SIP/2.0/UDP %s:%d;branch=z9hG4bK%s;rport\r\n'
                   'From: <sip:%s@127.0.0.1>;tag=%s\r\nTo: <sip:%s@127.0.0.1>\r\n'
                   'Call-ID: %s\r\nCSeq: %d REGISTER\r\nContact: <sip:%s@%s:%d>\r\n'
                   'Expires: %d\r\nMax-Forwards: 70\r\nUser-Agent: MyTel-loopback-registration-test\r\n%sContent-Length: 0\r\n\r\n') % (
                       self.uri,self.via,self.port,uuid.uuid4().hex,self.number,self.tag,self.number,
                       self.callid,self.sequence,self.number,self.advertised,self.port,expires,authorization)
        self.sock.sendto(message.encode(), self.target)
        while True:
            raw, address = self.sock.recvfrom(65535)
            if address != self.target:
                continue
            result = raw.decode(errors='replace')
            if 'Call-ID: '+self.callid not in result or 'CSeq: %d REGISTER' % self.sequence not in result:
                continue
            if result.startswith('SIP/2.0 100'):
                continue
            return result

    def register(self, expires=60):
        challenge = self.request(expires)
        if not challenge.startswith('SIP/2.0 401'):
            raise RuntimeError('Synthetic registration did not receive the expected digest challenge')
        match = re.search(r'^WWW-Authenticate:\s*Digest\s+(.+)$', challenge, re.I | re.M)
        if not match:
            raise RuntimeError('Missing isolated digest challenge')
        parameters = {key.lower(): quoted or bare for key, quoted, bare in re.findall(r'(\w+)=(?:"([^"]*)"|([^,\s]+))', match.group(1))}
        digest = lambda value: hashlib.md5(value.encode()).hexdigest()
        realm, nonce = parameters['realm'], parameters['nonce']
        ha1, ha2 = digest('%s:%s:%s' % (self.number,realm,self.password)), digest('REGISTER:'+self.uri)
        cnonce = secrets.token_hex(8)
        qop = 'auth' if 'auth' in parameters.get('qop','').split(',') else None
        response = digest('%s:%s:00000001:%s:auth:%s' % (ha1,nonce,cnonce,ha2)) if qop else digest('%s:%s:%s' % (ha1,nonce,ha2))
        fields = ['username="%s"'%self.number,'realm="%s"'%realm,'nonce="%s"'%nonce,'uri="%s"'%self.uri,'response="%s"'%response,'algorithm=MD5']
        if qop:
            fields += ['qop=auth','nc=00000001','cnonce="%s"'%cnonce]
        final = self.request(expires,'Authorization: Digest '+', '.join(fields)+'\r\n')
        if not final.startswith('SIP/2.0 200'):
            raise RuntimeError('Synthetic registration rejected: '+final.split('\r\n')[0])

    def close(self):
        self.sock.close()


def free_port(kind):
    with socket.socket(socket.AF_INET, kind) as reserve:
        reserve.bind(('127.0.0.1', 0))
        return reserve.getsockname()[1]


def until(function, label, timeout=8):
    deadline = time.monotonic()+timeout
    while time.monotonic()<deadline:
        result = function()
        if result:
            return result
        time.sleep(.15)
    raise AssertionError('Observation timed out: '+label)


def main(args):
    if os.name != 'posix' or os.geteuid() != 0:
        raise SystemExit('This opt-in isolated engine acceptance requires Linux root.')
    libs = Path(args.libs).resolve()
    adapter = Path(__file__).with_name('registration_collector.php')
    report = {'scope':'ephemeral loopback-only Asterisk, synthetic endpoint records', 'snapshots':[], 'checks':[],
              'asterisk_version':subprocess.check_output(['/usr/sbin/asterisk','-V'],universal_newlines=True).strip(),
              'source_hashes':{name:hashlib.sha256((libs/name).read_bytes()).hexdigest() for name in
                  ('paloControlPanelStatus.class.php','AGI_AsteriskManager2.class.php','mytelEndpointContacts.php') if (libs/name).is_file()}}
    def check(condition, label):
        report['checks'].append({'label':label,'pass':bool(condition)})
        print(('PASS ' if condition else 'FAIL ')+label,flush=True)
        if not condition:
            raise AssertionError(label)
    with tempfile.TemporaryDirectory(prefix='mytel-registration-',dir='/var/tmp') as temporary:
        root=Path(temporary)
        account=pwd.getpwnam('asterisk')
        directories={name:root/name for name in ('etc','lib','db','data','key','spool','run','log','agi','cache')}
        for directory in [root]+list(directories.values()):
            if directory != root:
                directory.mkdir()
            os.chown(str(directory),account.pw_uid,account.pw_gid)
        # This build needs its static XML module documentation to initialize
        # Stasis. Share only the installed read-only documentation assets.
        (directories['data']/'documentation').symlink_to('/var/lib/asterisk/documentation')
        mapping={'astetcdir':'etc','astvarlibdir':'lib','astdbdir':'db','astdatadir':'data','astkeydir':'key','astspooldir':'spool','astrundir':'run','astlogdir':'log','astagidir':'agi','astcachedir':'cache'}
        conf=directories['etc']; config=conf/'asterisk.conf'
        config.write_text('[directories]\nastmoddir => /usr/lib64/asterisk/modules\n'+''.join('%s => %s\n'%(key,directories[value]) for key,value in mapping.items())+'[options]\nrunuser=asterisk\nrungroup=asterisk\nsystemname=mytel-registration-lab\n')
        ami_port,sip_port=free_port(socket.SOCK_STREAM),free_port(socket.SOCK_DGRAM)
        legacy_port=free_port(socket.SOCK_DGRAM) if args.with_sip else None
        while args.with_sip and legacy_port in (sip_port,5038,5060):
            legacy_port=free_port(socket.SOCK_DGRAM)
        if ami_port in (5038,5060) or sip_port in (5038,5060):
            raise RuntimeError('Refusing a production-default test port')
        manager_secret,sip_secret=secrets.token_hex(24),secrets.token_hex(24)
        (conf/'manager.conf').write_text('[general]\nenabled=yes\nbindaddr=127.0.0.1\nport=%d\n[registration-lab]\nsecret=%s\nread=all\nwrite=all\n'%(ami_port,manager_secret))
        modules=['res_pjproject','res_sorcery_config','res_sorcery_memory','res_sorcery_astdb','res_pjsip','res_pjsip_authenticator_digest','res_pjsip_endpoint_identifier_user','res_pjsip_registrar','codec_ulaw','res_rtp_asterisk','res_pjsip_session','res_pjsip_sdp_rtp','res_pjsip_pubsub','res_pjsip_nat','chan_pjsip','bridge_holding','bridge_simple','bridge_builtin_features','res_parking','pbx_config']
        if args.with_sip:
            modules.append('chan_sip')
            (conf/'sip.conf').write_text('[general]\nudpbindaddr=127.0.0.1:%d\nallowguest=no\ntcpenable=no\ntlsenable=no\ndisallow=all\nallow=ulaw\nnat=force_rport,comedia\n[9501]\ntype=friend\nhost=dynamic\nsecret=%s\nqualify=no\ncontext=isolated-empty\n'%(legacy_port,sip_secret))
        (conf/'modules.conf').write_text('[modules]\nautoload=no\n'+''.join('load => %s.so\n'%name for name in modules))
        (conf/'http.conf').write_text('[general]\nenabled=no\n')
        (conf/'cdr.conf').write_text('[general]\nenable=no\n')
        (conf/'cel.conf').write_text('[general]\nenable=no\n')
        for filename in ('acl.conf','features.conf','indications.conf','pjproject.conf','udptl.conf'):
            (conf/filename).write_text('')
        (conf/'logger.conf').write_text('[logfiles]\nconsole => notice,warning,error\n')
        (conf/'extensions.conf').write_text('[general]\nstatic=yes\n[isolated-empty]\n')
        (conf/'res_parking.conf').write_text('[default]\nparkext=700\nparkpos=701-703\ncontext=isolated-parking\n')
        content='[loopback-udp]\ntype=transport\nprotocol=udp\nbind=127.0.0.1:%d\n'%sip_port
        for number, contacts, rewrite in [('9401',1,'yes'),('9402',3,'yes'),('9403',1,'no')]:
            content+='\n[%s]\ntype=endpoint\ntransport=loopback-udp\ncontext=isolated-empty\ndisallow=all\nallow=ulaw\nauth=auth%s\naors=%s\nrewrite_contact=%s\nforce_rport=yes\n[%s]\ntype=aor\nmax_contacts=%d\nremove_existing=yes\nqualify_frequency=0\nminimum_expiration=1\nmaximum_expiration=300\ndefault_expiration=60\n[auth%s]\ntype=auth\nauth_type=userpass\nusername=%s\npassword=%s\n'%(number,number,number,rewrite,number,contacts,number,number,sip_secret)
        (conf/'pjsip.conf').write_text(content)
        for file in conf.iterdir():
            os.chmod(str(file),0o600);os.chown(str(file),account.pw_uid,account.pw_gid)
        environment=dict(os.environ,MYTEL_REGISTRATION_PORT=str(ami_port),MYTEL_REGISTRATION_SECRET=manager_secret,MYTEL_REGISTRATION_WITH_SIP='1' if args.with_sip else '0')
        clients=[];manager=None
        with (root/'engine.log').open('w') as log:
            process=subprocess.Popen(['/usr/sbin/asterisk','-f','-C',str(config)],cwd=str(root),stdout=log,stderr=subprocess.STDOUT)
            try:
                def connected():
                    nonlocal manager
                    if process.poll() is not None:
                        raise RuntimeError('Isolated engine exited at startup')
                    try:
                        manager=Manager(ami_port,manager_secret);return True
                    except (OSError,RuntimeError):
                        return False
                until(connected,'isolated AMI startup')
                subprocess.run(['/usr/sbin/asterisk','-C',str(config),'-rx','core waitfullybooted'],stdout=subprocess.PIPE,check=True,timeout=12)
                def snapshot(label):
                    completed=subprocess.run(['php',str(adapter),str(libs)],env=environment,stdout=subprocess.PIPE,stderr=subprocess.PIPE,timeout=9)
                    if completed.returncode:
                        raise RuntimeError('Actual PHP collector failed: '+completed.stderr.decode(errors='replace')[-1200:])
                    data=json.loads(completed.stdout.decode());report['snapshots'].append({'label':label,'data':data});return data['phones']
                def client(number,source,**kwargs):
                    ua=RegistrarClient(number,source,sip_port,sip_secret,**kwargs);clients.append(ua);return ua
                initial=snapshot('initial-no-binding')
                check(initial['9401']['registered'] is False and initial['9401']['ip'] is None,'unregistered extension starts without a fabricated IP')
                first=client('9401','127.0.0.2',advertised='127.0.0.22',via='127.0.0.21');first.register()
                a=snapshot('first-registration-127.0.0.2')
                check(a['9401']['registered'] is True and a['9401']['ip']=='127.0.0.2','rewrite_contact=yes uses the received source instead of the advertised contact')
                check(a['9401'].get('registration_known') is True,'fresh expiring PJSIP binding is explicit known registration evidence')
                time.sleep(.3);stable=snapshot('steady-registration-127.0.0.2')
                check(stable['9401']['registered'] is True and stable['9401']['ip']=='127.0.0.2','successive snapshots keep the current registered address')
                second=client('9401','127.0.0.3');second.register()
                moved=snapshot('re-registration-127.0.0.3')
                check(moved['9401']['registered'] is True and moved['9401']['ip']=='127.0.0.3','actual re-registration replaces the old IP without a reload')
                time.sleep(.3);steady=snapshot('steady-new-address-127.0.0.3')
                check(steady['9401']['ip']=='127.0.0.3','a following snapshot never restores the stale address')
                multi_a=client('9402','127.0.0.4');multi_b=client('9402','127.0.0.5');multi_a.register();multi_b.register()
                multi=snapshot('two-simultaneous-contacts')
                report['multi_contact_raw']=manager.action('PJSIPShowContacts','ContactListComplete')
                check(multi['9402']['registered'] is True and multi['9402'].get('ip') is None,'multiple distinct current IPs are not reduced to an arbitrary primary')
                check(set(multi['9402'].get('contact_ips',[]))=={'127.0.0.4','127.0.0.5'},'both simultaneous binding addresses survive normalization')
                nat=client('9403','127.0.0.6',advertised='127.0.0.55',via='127.0.0.44');nat.register()
                advertised=snapshot('advertised-contact-versus-via')
                report['nat_case']={'actual_bound_source':'127.0.0.6','advertised_contact':'127.0.0.55','advertised_via':'127.0.0.44','phone':advertised['9403']}
                check(advertised['9403']['ip']=='127.0.0.55','rewrite_contact=no preserves the advertised contact destination instead of inventing a received address')
                check(advertised['9403']['contacts'][0]['via_address']=='127.0.0.44' and advertised['9403']['contacts'][0]['via_address']!=nat.source,
                      'Via sent-by stays client advertised and is never mislabeled as the received source')
                second.register(0);removed=snapshot('explicit-contact-removal')
                check(removed['9401']['registered'] is False and removed['9401']['ip'] is None and not removed['9401'].get('contacts'),'explicit removal clears registration and contact/IP metadata')
                second.register(2);snapshot('short-lived-registration')
                expired=until(lambda:(lambda data:data if not data['9401']['registered'] else None)(snapshot('expiry-poll')),'contact expiration',timeout=10)
                check(expired['9401']['ip'] is None and not expired['9401'].get('contacts'),'expired registration clears its previous IP and contacts')
                multi_a.register(0);one=snapshot('multi-contact-reduced-to-one')
                check(one['9402']['ip']=='127.0.0.5' and set(one['9402'].get('contact_ips',[]))=={'127.0.0.5'},'removing one binding leaves only the remaining current address')
                if args.with_sip:
                    legacy_a=RegistrarClient('9501','127.0.0.7',legacy_port,sip_secret);clients.append(legacy_a);legacy_a.register()
                    peers=manager.action('SIPPeers','PeerlistComplete')
                    peer=next(row for row in peers if row.get('ObjectName')=='9501')
                    report['chan_sip_events']=[dict(peer)]
                    check(peer.get('Status','').lower()=='unmonitored','actual dynamic chan_sip peer has qualification disabled')
                    sip_a=snapshot('chan-sip-dynamic-unmonitored')
                    check(sip_a['9501']['registered'] is True and sip_a['9501']['ip']=='127.0.0.7','an unmonitored dynamic SIP binding remains registered with its actual address')
                    check(sip_a['9501'].get('registration_known') is True,'dynamic SIP binding evidence is known independently of qualification')
                    legacy_b=RegistrarClient('9501','127.0.0.8',legacy_port,sip_secret);clients.append(legacy_b);legacy_b.register()
                    sip_b=snapshot('chan-sip-ip-replacement')
                    check(sip_b['9501']['registered'] is True and sip_b['9501']['ip']=='127.0.0.8','dynamic chan_sip re-registration replaces the old IP')
                    report['chan_sip_events'].append(next(row for row in manager.action('SIPPeers','PeerlistComplete') if row.get('ObjectName')=='9501'))
                    legacy_b.register(0);sip_removed=snapshot('chan-sip-unregister')
                    check(sip_removed['9501']['registered'] is False and sip_removed['9501']['ip'] is None and not sip_removed['9501'].get('contacts'),'dynamic chan_sip unregister clears its old address and binding metadata')
                    report['chan_sip_events'].append(next(row for row in manager.action('SIPPeers','PeerlistComplete') if row.get('ObjectName')=='9501'))
                report['asterisk_version']=subprocess.check_output(['/usr/sbin/asterisk','-V'],universal_newlines=True).strip()
                report['pass']=True
            finally:
                if manager is not None:manager.close()
                for ua in clients:ua.close()
                process.terminate()
                try:process.wait(timeout=5)
                except subprocess.TimeoutExpired:process.kill();process.wait()
                report['isolated_process_stopped']=process.poll() is not None
                if args.report:
                    Path(args.report).write_text(json.dumps(report,indent=2,sort_keys=True))
                    os.chmod(args.report,0o600)
                if not report.get('pass'):
                    print('Isolated engine diagnostics:\n'+(root/'engine.log').read_text(errors='replace')[-2500:],flush=True)


if __name__=='__main__':
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--libs',required=True)
    parser.add_argument('--report')
    parser.add_argument('--with-sip',action='store_true',help='Also test a separate loopback chan_sip registration listener')
    main(parser.parse_args())
