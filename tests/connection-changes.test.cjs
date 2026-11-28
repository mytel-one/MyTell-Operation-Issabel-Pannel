const test = require('node:test');
const assert = require('node:assert/strict');
const { ConnectionChanges } = require('../control_panel_en/themes/default/js/mytel-connection-changes.js');

function phone(ip, registered = true) {
    return {objtype: 'phones', channel: 'PJSIP/201', extension: '201', registered, ip};
}

function sample(...phones) {
    return {snapshot: true, timestamp: 2000000000, pbxchanges: phones};
}

test('one IP replacement records the old and new addresses while registration remains online', () => {
    const history = new ConnectionChanges();
    history.observe(sample(phone('192.0.2.4')));
    assert.equal(history.events.length, 0);
    history.observe(sample(phone('192.0.2.5')));
    history.observe(sample(phone('192.0.2.5')));
    assert.equal(history.events.length, 1);
    assert.equal(history.events[0].kind, 'address');
    assert.deepEqual(history.events[0].before, ['192.0.2.4']);
    assert.deepEqual(history.events[0].after, ['192.0.2.5']);
});

test('registration transitions, empty snapshots and reconnects do not create misleading address changes', () => {
    const history = new ConnectionChanges();
    history.observe(sample(phone(null, false)));
    history.observe(sample(phone('192.0.2.4')));
    history.observe(sample(phone(null, false)));
    assert.deepEqual(history.events.map(e => e.kind), ['offline', 'online']);
    history.interrupt();
    history.observe(sample(phone('192.0.2.9')));
    history.observe(sample());
    history.observe(sample(phone('192.0.2.9')));
    assert.equal(history.events.length, 2);
});

test('binding order and metadata refresh do not hide a real port or IPv6 route change', () => {
    const history = new ConnectionChanges();
    const row = contacts => ({...phone(null), contacts_known:true, contacts});
    const first = {address:'2001:db8::1', port:5060, expires_at:1200};
    const other = {address:'192.0.2.5', port:5080};
    history.observe(sample(row([first, other])));
    history.observe(sample(row([other, {...first, expires_at:1500}])));
    assert.equal(history.events.length, 0);
    history.observe(sample(row([other, {...first, port:5061}])));
    assert.deepEqual(history.events[0].after, ['192.0.2.5:5080','[2001:db8::1]:5061']);
    history.observe(sample({...row([]),contacts_known:false}));
    history.observe(sample(row([other])));
    assert.equal(history.events.length, 1);
});

test('retains only the latest twenty observations for the open tab', () => {
    const history = new ConnectionChanges();
    for (let n = 1; n <= 30; n++) history.observe(sample(phone('192.0.2.' + n)));
    assert.equal(history.events.length, 20);
    assert.equal(history.events[0].after[0], '192.0.2.30');
    assert.equal(history.events[19].after[0], '192.0.2.11');
});

test('a missing contact inventory cannot manufacture an offline and online transition', () => {
    const history = new ConnectionChanges();
    const first = {...phone('192.0.2.5'), contacts_known: true};
    history.observe(sample(first));
    history.observe(sample({...phone(null, false), contacts_known: false}));
    history.observe(sample({...phone(null, false), contacts_known: true, registration_known: false}));
    history.observe(sample(first));
    assert.equal(history.events.length, 0);
});

test('an available legacy SIP peer address can change without PJSIP contact rows', () => {
    const history = new ConnectionChanges();
    const sip = ip => ({...phone(ip), channel: 'SIP/201', ip_source: 'sip-peer', contacts: []});
    history.observe(sample(sip('192.0.2.8')));
    history.observe(sample(sip('192.0.2.9')));
    assert.deepEqual(history.events[0].after, ['192.0.2.9']);
});
