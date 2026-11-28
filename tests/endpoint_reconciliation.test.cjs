// Executes the real legacy controller reconciliation and update methods.
const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

function harness(variant){
    const source=fs.readFileSync(path.join(__dirname,'..',variant,'themes/default/js/javascript.js'),'utf8');
    const context=vm.createContext({console,window:{alert(){}},location:{reload(){}},contarPhones(){},refreshAgents(){},renderInitialQueues(){},Ember:{run:{scheduleOnce(_queue,_target,callback){callback();}}}});
    const helpers=source.indexOf('function mytelSnapshotRecord');
    if(helpers>=0)vm.runInContext(source.slice(helpers,source.indexOf('// Retain unchanged models',helpers)),context);
    const start=source.indexOf('        manejarRespuestaSnapshot: function(response)');
    const end=source.indexOf('// Mandar a actualizar',start);
    assert.ok(start>=0&&end>start,'actual legacy controller methods found');
    const controller=vm.runInContext('({'+source.slice(start,end)+'})',context);
    const activeStart=source.indexOf('setActive: function(active)');
    const activeEnd=source.indexOf('// Estado de la extensión',activeStart);
    const setActive=vm.runInContext('('+source.slice(activeStart,activeEnd).replace(/^setActive:\s*/,'').trim().replace(/,$/,'')+')',context);
    function Active(data){Object.assign(this,data);this.get=key=>this[key];}
    context.App={ActiveChannel:{create:data=>new Active(data)},ticks:{initTick(){}}};
    function Model(data){Object.assign(this,data);this.get=key=>this[key];this.set=(key,value)=>{this[key]=value;};this.setActive=setActive;this.setActive(this.active||[]);}
    function panel(){return {items:[],get(key){return key==='length'?this.items.length:this[key];},set(key,value){this[key]=value;},objectAt(index){return this.items[index];},addTypedObject(data){this.items.push(new Model(data));},removeAt(index){this.items.splice(index,1);},findIndexBy(key,value){const index=this.items.findIndex(item=>item.get(key)===value);return index<0?null:index;},filterBy(key,value){return this.items.filter(item=>item.get(key)===value);}};}
    for(const key of ['extensions','area1','area2','area3','area4','area5','area6','area7','area8','area9','queues','dahdi','iptrunks','conferences','parkinglots'])controller[key]=panel();
    controller.get=key=>controller[key];controller.set=(key,value)=>{controller[key]=value;};
    return {controller,phone:()=>controller.extensions.items[0]};
}
function phone(ip,extra={}){return {objtype:'phones',changetype:'create',channel:'PJSIP/201',tech:'PJSIP',extension:'201',description:'Reception',current_area:'Extension',registered:true,ip,active:[],...extra};}
function snapshot(record){return {snapshot:true,timestamp:1700000000,pbxchanges:record?[record]:[]};}

for(const variant of ['control_panel','control_panel_en']){
    test(`${variant}: provided IP changes update the existing registered Ember object`,()=>{
        const h=harness(variant);h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10')));const original=h.phone();
        h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.20')));
        assert.equal(h.phone(),original,'an address change must not recreate the extension');assert.equal(h.phone().get('registered'),true);assert.equal(h.phone().get('ip'),'192.0.2.20');
    });
    test(`${variant}: a complete record clears an omitted old address instead of retaining it`,()=>{
        const h=harness(variant);h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10')));
        const gone=phone(undefined,{registered:false});delete gone.ip;h.controller.manejarRespuestaSnapshot(snapshot(gone));
        assert.equal(h.phone().get('ip'),null);assert.equal(h.phone().get('registered'),false);
    });
    test(`${variant}: snapshot data and call arrays remain plain unmodified input`,()=>{
        const h=harness(variant);const record=phone('192.0.2.10',{active:[{Channel:'PJSIP/201-a',Uniqueid:'1700000000.1',ChannelStateDesc:'Up',Since:1700000000}]});const initial=snapshot(record);const before=JSON.stringify(initial);
        h.controller.manejarRespuestaSnapshot(initial);assert.equal(JSON.stringify(initial),before);assert.equal(typeof initial.pbxchanges[0].active[0].get,'undefined');
        const changed=snapshot(phone('192.0.2.20'));const changedBefore=JSON.stringify(changed);h.controller.manejarRespuestaSnapshot(changed);assert.equal(JSON.stringify(changed),changedBefore);
    });
    test(`${variant}: disappearing contacts clear contact metadata as well as the scalar IP`,()=>{
        const h=harness(variant);h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10',{contacts:[{address:'192.0.2.10'}],ip_source:'pjsip-contact-uri',contact_count:1})));
        h.controller.manejarRespuestaSnapshot(snapshot(phone(null,{registered:false})));
        assert.equal(h.phone().get('ip'),null);assert.deepEqual(JSON.parse(JSON.stringify(h.phone().get('contacts'))),[]);assert.equal(h.phone().get('ip_source'),null);
    });
    test(`${variant}: multi-contact changes update metadata while registration remains true`,()=>{
        const h=harness(variant);h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10',{contacts:[{id:'one',address:'192.0.2.10',via_address:'198.51.100.1'}],ip_source:'pjsip-contact-uri',contact_count:1,contacts_known:true,selected_contact_id:'one'})));const original=h.phone();
        h.controller.manejarRespuestaSnapshot(snapshot(phone(null,{contacts:[{id:'one',address:'192.0.2.20',via_address:'198.51.100.2'},{id:'two',address:'2001:db8::20'}],contact_ips:['192.0.2.20','2001:db8::20'],ip_source:null,contact_count:2,contacts_known:true,selected_contact_id:null})));
        assert.equal(h.phone(),original);assert.equal(original.get('registered'),true);assert.equal(original.get('ip'),null);assert.equal(original.get('contacts')[0].address,'192.0.2.20');assert.equal(original.get('contacts')[0].via_address,'198.51.100.2');assert.equal(original.get('selected_contact_id'),null);assert.equal(original.get('contact_count'),2);
    });
    test(`${variant}: full-record registration certainty can clear without rewriting static readiness`,()=>{
        const h=harness(variant);h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10',{registration_known:true})));
        h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10',{registration_known:false})));
        assert.equal(h.phone().get('registered'),true);assert.equal(h.phone().get('registration_known'),false);
    });
    test(`${variant}: omitted readiness does not preserve an old actionable registered flag`,()=>{
        const h=harness(variant);h.controller.manejarRespuestaSnapshot(snapshot(phone('192.0.2.10')));
        const unknown=phone(null);delete unknown.registered;h.controller.manejarRespuestaSnapshot(snapshot(unknown));
        assert.equal(h.phone().get('registered'),false);assert.equal(h.phone().get('registration_known'),false);
    });
    test(`${variant}: fallback trunk frames clear omitted endpoint metadata too`,()=>{
        const h=harness(variant);const trunk={objtype:'iptrunks',channel:'PJSIP/example',registered:true,ip:'192.0.2.30',contacts:[{address:'192.0.2.30'}],transport:'TLS',active:[]};h.controller.manejarRespuestaSnapshot(snapshot(trunk));
        h.controller.manejarRespuestaSnapshot(snapshot({objtype:'iptrunks',channel:'PJSIP/example',registered:false,active:[]}));const current=h.controller.iptrunks.objectAt(0);
        assert.equal(current.get('ip'),null);assert.equal(current.get('transport'),null);assert.deepEqual(JSON.parse(JSON.stringify(current.get('contacts'))),[]);
    });
}
