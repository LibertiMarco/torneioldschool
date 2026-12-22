const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const page = fs.readFileSync(__dirname + '/../api/gestione_giocatori.php', 'utf8');
const source = page.slice(page.indexOf('const duplicateDialog ='), page.indexOf('const formModifica', page.indexOf('const duplicateDialog =')));
const end = source.indexOf('\nconst ', source.indexOf("formCrea.addEventListener"));
const script = end < 0 ? source : source.slice(0, end);
async function scenario(duplicate, decision, fails = false) {
    let handler, close, submits = 0, alerts = 0;
    const dialog = {querySelector: () => ({focus() {}}), addEventListener: (_, cb) => close = cb,
        showModal() {this.returnValue = decision; close();}};
    const form = {elements: {conferma_omonimo:{value:'0'}, nome:{value:'Mario'}, cognome:{value:'Rossi'}},
        addEventListener: (_, cb) => handler = cb,
        requestSubmit() {submits++; let prevented = false; handler({preventDefault(){prevented=true;}}); assert.equal(prevented, false);}};
    vm.runInNewContext(script, {formCrea: form, document:{createElement:()=>dialog, body:{appendChild(){}}},
        FormData: class {delete(){} set(){}}, fetch:async()=>({ok:!fails,json:async()=>({duplicate})}),
        window:{alert(){alerts++;}}, Error, Promise});
    await handler({preventDefault(){},submitter:{}});
    assert.equal(submits, !fails && (!duplicate || decision === 'continue') ? 1 : 0);
    assert.equal(alerts, fails ? 1 : 0);
    assert.equal(form.elements.conferma_omonimo.value, '0');
}
(async()=>{await scenario(false); await scenario(true,'cancel'); await scenario(true,'continue'); await scenario(false,null,true); console.log('Duplicate confirmation tests passed');})();
