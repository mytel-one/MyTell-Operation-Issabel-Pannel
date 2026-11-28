const test = require('node:test');
const assert = require('node:assert/strict');
const ui = require('../control_panel/themes/default/js/mytel-ui.js');

test('search accepts Persian and Arabic extension digits and Arabic letter variants', () => {
    const phone = {extension: '201', description: 'علی کیانی', channel: 'PJSIP/201', registered: true};
    assert.equal(ui.matches(phone, '۲۰۱', 'all'), true);
    assert.equal(ui.matches(phone, '٢٠١', 'online'), true);
    assert.equal(ui.matches(phone, 'علي كياني', 'all'), true);
    assert.equal(ui.matches(phone, '202', 'all'), false);
});

test('status filters distinguish offline, available, ringing and actual conversations', () => {
    const available = {registered: true, active: []};
    const offline = {registered: false, active: []};
    const ringing = {registered: true, active: [{ChannelStateDesc: 'Ringing'}]};
    const busy = {registered: true, active: [{ChannelStateDesc: 'Up'}]};
    assert.equal(ui.phoneState(available), 'online');
    assert.equal(ui.phoneState(offline), 'offline');
    assert.equal(ui.phoneState(ringing), 'ringing');
    assert.equal(ui.phoneState(busy), 'busy');
    assert.equal(ui.matches(ringing, '', 'busy'), false);
    assert.equal(ui.matches(ringing, '', 'online'), true);
    assert.equal(ui.matches(busy, '', 'online'), true);
    assert.equal(ui.matches(offline, '', 'online'), false);
});

test('metrics count current models and queued callers without counting call legs twice', () => {
    const phones = [
        {registered: true, active: []},
        {registered: true, active: [{ChannelStateDesc: 'Up'}, {ChannelStateDesc: 'Up'}]},
        {registered: false, active: []},
        {registered: true, active: [{ChannelStateDesc: 'Ringing'}]}
    ];
    assert.deepEqual(ui.summarize(phones, [{callers: [{}, {}]}, {callers: [{}]}]), {all: 4, online: 3, offline: 1, busy: 1, waiting: 3});
    assert.deepEqual(ui.summarize([], []), {all: 0, online: 0, offline: 0, busy: 0, waiting: 0});
});

test('search and counters work with Ember models and zero-valued extensions', () => {
    const phone = {get: key => ({extension: 0, description: null, registered: 1, trunkstate: 'Up', active: []}[key])};
    assert.equal(ui.matches(phone, '۰', 'busy'), true);
    assert.equal(ui.matches(phone, 'unknown', 'all'), false);
    assert.equal(ui.summarize([phone], []).busy, 1);
});

test('the English and Persian UI behavior bundles stay identical', () => {
    const fs = require('node:fs');
    assert.equal(fs.readFileSync(require.resolve('../control_panel/themes/default/js/mytel-ui.js'), 'utf8'), fs.readFileSync(require.resolve('../control_panel_en/themes/default/js/mytel-ui.js'), 'utf8'));
});

test('registration counts stay accurate even when an unregistered device retains a call', () => {
    const phone = {registered: false, active: [{ChannelStateDesc: 'Up'}]};
    assert.equal(ui.phoneState(phone), 'busy');
    assert.equal(ui.matches(phone, '', 'online'), false);
    assert.equal(ui.matches(phone, '', 'offline'), true);
    assert.deepEqual(ui.summarize([phone], []), {all: 1, online: 0, offline: 1, busy: 1, waiting: 0});
});

test('saved directory preferences validate favorites and reject unsupported layouts and teams',()=>{
    assert.deepEqual(ui.sanitizePreferences({favorites:['201','201','<script>','*72','',42],view:'favorites',team:'area3',display:'list'}),{favorites:['201','*72'],view:'favorites',team:'area3',display:'list'});
    assert.deepEqual(ui.sanitizePreferences({favorites:'all',view:'bad',team:'area99',display:'script'}),{favorites:[],view:'all',team:'all',display:'cards'});
    assert.equal(ui.sanitizePreferences({favorites:Array.from({length:2100},(_,index)=>String(index))}).favorites.length,2000);
});

test('endpoint addresses distinguish contact URI hosts from advertised Via and do not pick an active multi-contact address',()=>{
    const phone={extension:'201',registered:true,ip:null,ip_source:null,contact_count:2,contact_ips:['192.0.2.10','2001:db8::20'],contacts_known:true,contact_details_known:true,contacts:[{id:'one',address:'192.0.2.10',port:5060,address_source:'contact-uri',via_address:'198.51.100.9',via_port:40100,status:'NonQualified'},{id:'two',address:'2001:db8::20',port:5070,address_source:'contact-uri',status:'Reachable'}]};
    const info=ui.endpointInfo(phone);
    assert.deepEqual(info.addresses,['192.0.2.10','2001:db8::20']);
    assert.equal(info.contacts[0].viaAddress,'198.51.100.9');
    assert.equal(info.label,'2 contacts · 192.0.2.10, 2001:db8::20');
    assert.equal(info.addresses.includes('198.51.100.9'),false);
    assert.equal(ui.matches(phone,'198.51.100.9','all'),true,'Via is searchable but not relabeled as the contact host');
    assert.equal(ui.matches(phone,'2001:db8::20','online'),true);
});

test('contact disappearance removes the address caption and unavailable data stays unknown',()=>{
    assert.equal(ui.endpointInfo({registered:false,ip:null,contacts:[],contact_count:0,contacts_known:true}).label,'No active contact');
    assert.equal(ui.endpointInfo({registered:true,ip:null,contacts:[],contacts_known:false}).label,'Address not reported');
    assert.equal(ui.endpointInfo({registered:true,ip:'192.0.2.10',ip_source:'sip-peer'}).label,'SIP peer 192.0.2.10');
});

test('unproven registration is Unknown and is excluded from both online and offline counts',()=>{
    const readyStatic={extension:'201',registered:true,registration_known:false,active:[]};
    assert.equal(ui.registrationState(readyStatic),'unknown');assert.equal(ui.phoneState(readyStatic),'unknown');
    assert.equal(ui.matches(readyStatic,'','offline'),false);assert.equal(ui.matches(readyStatic,'','online'),false);assert.equal(ui.matches(readyStatic,'','unknown'),true);
    assert.deepEqual(ui.summarize([readyStatic],[]),{all:1,online:0,offline:0,busy:0,waiting:0});
    assert.equal(ui.registrationState({registered:true}),'online','older explicit registration remains compatible');
});
