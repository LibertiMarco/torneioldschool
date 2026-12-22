const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const page = fs.readFileSync(process.argv[2] || __dirname + '/../api/gestione_giocatori.php', 'utf8');
const script = [...page.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/g)]
    .map(match => match[1]).find(code => code.includes('const selectAzione ='))
    .replace(/<\?= json_encode\(\$goalExtraTeamMap,[\s\S]*?\?>/, '{}');
function element(value = '') {
    const classes = new Set();
    return {value, dataset: {}, style: {}, events: {}, options: [], selectedOptions: [], children: [],
        classList: {add: name => classes.add(name), remove: name => classes.delete(name), contains: name => classes.has(name)},
        setAttribute(){}, addEventListener(name, callback){this.events[name] = callback;},
        append(...nodes){this.children.push(...nodes);}, appendChild(node){this.append(node);},
        replaceChildren(){this.children = [];}, after(){}, focus(){}, querySelectorAll(){return [];},
        get childElementCount(){return this.children.length;}};
}
const ids = new Map();
const sections = new Map(['crea','modifica','elimina','associazioni','gol-extra','import','sostituisci'].map(name => ['.form-' + name, element()]));
const events = {};
const document = {
    getElementById(id) {
        if (/Alert$/.test(id)) return null;
        if (!ids.has(id)) ids.set(id, element(id === 'currentAction' || id === 'azione' ? 'crea' : ''));
        return ids.get(id);
    },
    querySelector: name => sections.get(name),
    createElement: () => element(), body: element(),
    addEventListener: (name, callback) => events[name] = callback,
};
// Include a player: the early initialization used to call an unavailable photo helper.
ids.set('replacementNew', element());
ids.get('replacementNew').options = [{value:'42', text:'Mario Rossi', dataset:{photo:'/mario.jpg'}}];
const context = vm.createContext({document, Option: function(text,value){return {text,value};}});
vm.runInContext(script, context);
assert.equal(typeof ids.get('azione').events.change, 'function');
// The next script defines the shared helpers before DOMContentLoaded.
let photos = 0;
context.createAssocPlayerPhoto = () => {photos++; return element();};
context.searchGiocatoreInput = null;
context.selectGiocatore = null;
events.DOMContentLoaded();
assert.equal(photos, 1);
for (const action of ['modifica','elimina','associazioni','sostituisci','import','gol_extra','crea']) {
    ids.get('azione').events.change({target:{value:action}});
    const active = '.form-' + action.replace('_','-');
    for (const [name, section] of sections) assert.equal(section.classList.contains('hidden'), name !== active, action + ': ' + name);
}
console.log('Photo initialization and all action switches passed');
