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
const downloads=[];
const component=new Function('MarkLabelsButton','divisionForm','divisionRequestId','FileSaver',script)(
    {},divisionForm,()=> 'stable-uuid',{saveAs:(...args)=>downloads.push(args)});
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
 const pdf = new Blob(['test'], {type:'application/pdf'});
 let requests=0;
 global.axios.get=async(url, config)=>{
     requests++;
     assert.equal(url, '/api/mark-code/42/division/op-1/labels');
     assert.equal(config.responseType, 'blob');
     return {data:pdf};
 };
 ctx.operation={id:'op-1',stage:'registering',issued_labels_ready:true};
 await Promise.all([component.methods.printIssued.call(ctx),component.methods.printIssued.call(ctx)]);
 assert.equal(requests,1);
 assert.deepEqual(downloads,[[pdf,'division_op-1.pdf']]);
 const Vue = require(base + '/node_modules/vue');
 const compiled=compiler.compileToFunctions(html);
 const vm=new Vue({...component,...compiled,propsData:{code:{MARKCODE:42}}});
 vm.$store={getters:{'AUTH/HAS_PERMISSION':()=>true}};
 function labelsIn(op) {
     vm.operation=Object.assign({original_quantity:10,quantities:[1],remaining:9,children:[]},op);
     function strings(node) {
         return [node.text || '',...(node.children || []).flatMap(strings)];
     }
     return strings(vm._render()).join(' ');
 }
 assert(!labelsIn({stage:'emitting',issued_labels_ready:false}).includes('Печать новых марок'));
 assert(labelsIn(ctx.operation).includes('Печать новых марок'));
 assert(!labelsIn({stage:'done',issued_labels_ready:true}).includes('Печать новых марок'));
 console.log('UI: validation, confirmation wiring and double-click protection OK');
})().catch(e=>{console.error(e);process.exit(1)});
