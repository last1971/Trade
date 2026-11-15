const fs = require('fs');
const assert = require('assert');
const base = require('path').resolve(__dirname, '../..');
const compiler = require(base + '/node_modules/vue-template-compiler');
const helpers = fs.readFileSync(base + '/resources/js/helpers/markDivision.js', 'utf8').replace(/export /g, '');
const {divisionForm} = new Function(helpers + ';return {divisionForm};')();
for (const values of [[0],[-1],[1.1],['1e2'],[''],[190],[100,90]]) assert.equal(divisionForm(values,190).valid,false);
assert.equal(divisionForm([100,89],190).remaining,1);
const s = compiler.parseComponent(fs.readFileSync(base+'/resources/js/components/markCode/MarkCodeDivision.vue','utf8'));
let script=s.script.content.replace(/^import .*;$/mg, '').replace('export default', 'return');
const component=new Function('MarkLabelsButton','divisionForm','divisionRequestId',script)({},divisionForm,()=> 'stable-uuid');
const html=s.template.content;
assert(html.includes('@click="confirmation = false"'));
assert(html.includes('Таки да, уверен'));
let postCount=0;
global.axios={post:async()=>{postCount++;return {data:{operation:{stage:'emitting'}}};}};
const ctx={...component.data(),form:divisionForm([50,30],190),rows:[{value:50},{value:30}],code:{MARKCODE:42},unavailable:'',active:true,
 schedule(){},accept(op){this.operation=op;},message(){return 'error';}};
(async()=>{
 await Promise.all([component.methods.start.call(ctx),component.methods.start.call(ctx)]);
 assert.equal(postCount,1);assert.equal(ctx.requestId,'stable-uuid');assert.equal(ctx.confirmation,false);
 ctx.form=divisionForm([190],190);await component.methods.start.call(ctx);assert.equal(postCount,1);
 console.log('UI: validation, confirmation wiring and double-click protection OK');
})().catch(e=>{console.error(e);process.exit(1)});
