const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(path.join(__dirname, '..', 'checkout.php'), 'utf8').replace(/\r\n/g, '\n');
function section(from, to) {
    const start = source.indexOf(from), end = source.indexOf(to, start);
    assert(start >= 0 && end > start);
    return source.slice(start, end);
}
const orderSource = section('async function createOrder() {', '/**\n * Complete order after payment');
const paypalSource = section('function setupPayPalButton() {', 'async function calculateShipping()');

function fixture({status = 200, json = {success:true, order_id:42, order_number:'FAS-00042'}, noQuote = false, transport = false, nonJson = false, valid = true, alternative = false, card = false} = {}) {
    const seen = {requests:[], alerts:[], logs:[], payments:[], waits:[], invalidated:0, focused:0, validate:0, rendered:0};
    const values = {first_name:'Synthetic', last_name:'Buyer', email:'buyer@example.invalid', phone:'', address1:'1 Test Plaza', address2:'', city:'Example', state:'OR', zip:'97035', notes:''};
    const form = {...Object.fromEntries(Object.entries(values).map(([k,value]) => [k,{value}])), checkValidity:() => valid, reportValidity() { seen.validate++; }};
    const nodes = {'checkout-form':form,'calculate-shipping-btn':{focus(){seen.focused++;}},'paypal-button-container':{replaceChildren(){},appendChild(){}}};
    if (alternative) {
        nodes['paypal-retry-guidance'] = {hidden:true,focus(){this.focused=true;}};
        nodes['paypal-retry-card-link'] = {hidden:true};
        if (card) nodes['checkout-paypal-card'] = {querySelector:()=>({})};
    }
    const context = vm.createContext({
        window:{FASOrderRecovery:{canStart:() => true, wait:r=>seen.waits.push(r.status), pending:()=>false,render(){seen.rendered++;}}},
        document:{getElementById:id=>nodes[id],documentElement:{getAttribute:()=>null}, addEventListener(){},createElement:()=>({})},
        paypal:{getFundingSources:()=>['paypal'], Buttons(config){ seen.button=config; return {isEligible:()=>true,render:async()=>{}}; }},
        getCheckoutItems:()=>[{id:6504,name:'Synthetic crankshaft kit',sku:'10299 B FAS',price:330.56,quantity:1}],
        getCheckoutSubtotal:()=>330.56, getCheckoutMode:()=>'cart',
        pendingOrderResult:null, selectedShippingRate:noQuote?null:{index:0,cost:0}, applePayShippingQuoteId:noQuote?null:'synthetic-free-quote', appliedCoupon:null,
        fetch:async (url,options)=>{seen.requests.push([url,JSON.parse(options.body)]);if(transport)throw new TypeError('Load failed');
            return {status,ok:status===200,json:async()=>{if(nonJson)throw new SyntaxError('Expected JSON');return json;}};
        },
        console:{error(){},log(){}}, setTimeout(){}, checkoutPaymentMethod:'paypal',checkoutRequestTrace:()=>({request:1,header:'synthetictraceref.1'}), selectCheckoutMethod(){}, checkoutProviderIssue:()=>null, checkoutDiagnostic:(stage,method,metadata)=> { if (stage.endsWith('_failed')) seen.logs.push({stage,method,...metadata}); },
        trackCheckoutEvent:(event)=>seen.payments.push(event), alert:m=>seen.alerts.push(m),
        invalidateShippingSelection:()=>{seen.invalidated++;}
    });
    const run = vm.runInContext(orderSource + paypalSource + '; ({createOrder, setupPayPalButton})',context);
    run.setupPayPalButton();
    return {seen,nodes,...run};
}

(async () => {
    let f=fixture({noQuote:true});
    assert.equal(await f.createOrder(),null);
    assert.equal(f.seen.requests.length,0);
    f=fixture({valid:false});
    assert.equal(await f.createOrder(),null);
    assert.equal(f.seen.requests.length,0);

    f=fixture();
    const actions={order:{create:async d=>d}};
    const created=await f.seen.button.createOrder({},actions);
    assert.equal(created.purchase_units[0].custom_id,'FAS-CHECKOUT-42');
    assert.equal(f.seen.requests[0][1].total_amount,330.56);
    assert.equal(f.seen.requests[0][1].shipping_cost,0);
    await assert.rejects(f.seen.button.createOrder({}, {order:{create:async()=>{throw new Error('private@example.invalid')}}}));
    assert.equal(f.seen.logs[0].stage,'provider_order_failed');
    assert.equal(f.seen.logs[0].order,42);
    assert(!JSON.stringify(f.seen.logs).includes('@'));

    for (const [status,code] of [[400,'invalid_shipping'],[409,'shipping_changed']]) {
        f=fixture({status,json:{code,error:'internal message'}});
        assert.equal(await f.createOrder(),null);
        assert.equal(f.seen.invalidated,1);
        assert.equal(f.seen.focused,1);
        assert.match(f.seen.alerts[0],/Calculate Shipping again/);
        assert.equal(f.seen.logs[0].status,status);
        assert.equal(f.seen.logs[0].issue,code);
    }

    for (const [config,kind,status] of [
        [{transport:true},'transport',null],
        [{status:502,nonJson:true},'invalid_response',502],
        [{status:400,json:{code:'unavailable',error:'internal response'}},'unavailable',400],
        [{status:400,json:{code:'private-code@example.invalid',error:'do not expose this'}},'rejected',400],
        [{json:{success:true}},'invalid_response',200],
    ]) {
        f=fixture(config);
        let error;
        try { await f.seen.button.createOrder({},actions); } catch (e) { error=e; }
        assert(error);
        f.seen.button.onError(error);
        assert.equal(f.seen.alerts.length,1);
        assert.equal(f.seen.logs.length,1);
        assert.equal(f.seen.logs[0].issue,kind);
        assert.equal(f.seen.logs[0].status,status);
        assert(!JSON.stringify(f.seen.logs).includes('@'));
        assert(!f.seen.alerts[0].includes('do not expose'));
    }

    f=fixture({status:503,nonJson:true});
    assert.equal(await f.createOrder(),null);
    assert.deepEqual(f.seen.waits,[503]);
    assert.match(f.seen.alerts[0],/wait before trying again/);

    f=fixture();
    f.seen.button.onError(new Error('Synthetic provider error'));
    assert.equal(f.seen.logs[0].stage,'provider_button_failed');
    assert.equal(f.seen.payments[0],'payment_error');
    assert.equal(f.seen.alerts.length,1);
    for (const card of [false,true]) {
        f=fixture({alternative:true,card});
        const note=f.nodes['paypal-retry-guidance'], link=f.nodes['paypal-retry-card-link'];
        assert.equal(note.hidden,true);
        f.seen.button.onError(new Error('Synthetic provider handoff error'));
        assert.equal(note.hidden,false);
        assert.equal(note.focused,true);
        assert.equal(link.hidden,!card);
        assert.equal(f.seen.alerts.length,0);
        assert.equal(f.seen.requests.length,0);
        f.seen.button.onClick();
        assert.equal(note.hidden,true);
    }
    console.log('PASS: free shipping, recovery, privacy-safe diagnostics, service cooldown, and accessible PayPal fallback');
})().catch(e => { console.error(e); process.exit(1); });
