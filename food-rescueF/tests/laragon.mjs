// Opt-in Laragon integration test. Requires an already migrated, disposable local
// ikram_qa_* MySQL schema, the built SPA and Chrome. Never resets existing data.
import { spawn, execFileSync } from "node:child_process";
import { mkdtempSync, mkdirSync } from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { randomBytes } from "node:crypto";
import { setTimeout as sleep } from "node:timers/promises";
import assert from "node:assert/strict";

const schema = process.env.DB_DATABASE;
assert.match(schema || "", /^ikram_qa_[a-z0-9_]+$/);
assert.equal(process.env.APP_ENV, "testing");
const root = mkdtempSync(join(tmpdir(), "ikram-integration-"));
mkdirSync(join(root, "framework/views"), { recursive: true });
const clients = [];
const password = randomBytes(18).toString("hex");
const env = {
  ...process.env, DB_CONNECTION: "mysql", DB_HOST: "127.0.0.1", DB_URL: "",
  APP_DEBUG: "false", APP_ENV: "testing", CACHE_STORE: "array", SESSION_DRIVER: "array",
  LARAVEL_STORAGE_PATH: root, LOG_CHANNEL: "errorlog", QUEUE_CONNECTION: "database",
  BROADCAST_CONNECTION: "reverb", REVERB_PUBLISH_HOST: "127.0.0.1",
  BCRYPT_ROUNDS: "4", QA_PASSWORD: password, APP_URL: "http://127.0.0.1:18771",
};
function php(body) {
  const input = String.raw`<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
if (!$app->environment('testing') || $db->getDatabaseName() !== getenv('DB_DATABASE')
    || $db->getConfig('host') !== '127.0.0.1' || $db->getDriverName() !== 'mysql'
    || $db->scalar('select database()') !== getenv('DB_DATABASE')
    || $app->configurationIsCached() || !$app['db']->getSchemaBuilder()->hasColumn('foods','cancelled_quantity')) exit(2);
`;
  return JSON.parse(execFileSync("php", [], {env, input: input + body, encoding: "utf8", stdio: ["pipe", "pipe", "pipe"]}));
}
function start(args, command = "php") {
  const process = spawn(command, args, { env, windowsHide: true, stdio: ["ignore", "ignore", "pipe"] });
  clients.push(process);
  process.stderr.on("data", chunk => {
    for (const error of String(chunk).matchAll(/SQLSTATE\[\w+\]|[a-zA-Z]+Exception|Fatal error|Failed to listen/g)) console.error(error[0]);
  });
  return process;
}
async function until(check, label, ms = 15000) {
  const end = Date.now() + ms;
  do {
    const result = await check();
    if (result) return result;
    await sleep(80);
  } while (Date.now() < end);
  throw Error("Timed out: " + label);
}
const accounts = php(String.raw`
$terms = app(App\Services\TermsService::class);
$users = [];
foreach (['restaurant','restaurant','beneficiary','beneficiary','volunteer','volunteer','admin'] as $i=>$role) {
    $u=App\Models\User::create(['full_name'=>"QA $role $i",'email'=>bin2hex(random_bytes(8)).'@example.test',
        'phone'=>'+9677'.random_int(10000000,99999999),'role'=>$role,'password'=>getenv('QA_PASSWORD')]);
    $terms->recordAcceptance($u,$terms->currentVersion());
    if($role==='restaurant') $u->donorOrganization()->forceCreate([
        'org_name'=>"QA $i",'donor_type'=>'bakery','commercial_lic'=>'QA-'.$u->id,'address'=>'QA street',
        'contact_person'=>'QA contact','national_id'=>'1234567890','phone_number'=>$u->phone,
        'registration_document_path'=>'qa/doc','identity_front_path'=>'qa/front','identity_back_path'=>'qa/back',
        'review_status'=>'approved','is_active'=>true,'workflow_version'=>1,
    ]);
    if($role==='volunteer') $u->volunteer()->forceCreate(['full_name'=>$u->full_name,'phone_number'=>$u->phone,
        'availability_status'=>'available','review_status'=>'approved','vehicle_type'=>'car']);
    if($role==='beneficiary') $u->beneficiary()->forceCreate(['beneficiary_type'=>'individual','review_status'=>'approved',
        'phone_number'=>$u->phone,'address'=>'QA street','family_members_count'=>2,'daily_limit'=>100]);
    $users[]=['id'=>$u->id,'role'=>$role,'email'=>$u->email,'token'=>$u->createToken('isolation')->plainTextToken];
}
echo json_encode($users);
`);
env.ADMIN_EMAIL = accounts[6].email;
const ids = accounts.map(u => u.id);
const addr = "http://127.0.0.1:18771";
async function api(i, method, route, body, port = 18771, allowed = [200, 201]) {
  const res = await fetch("http://127.0.0.1:"+port+"/api/"+route, {
    method, headers: { Accept: "application/json", "Content-Type": "application/json", Authorization: "Bearer "+accounts[i].token },
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const data = await res.json().catch(() => ({}));
  if (!allowed.includes(res.status)) throw Error(method+" "+route+" HTTP "+res.status+" validation "+Object.keys(data.errors || {}));
  return { status: res.status, data };
}
const food = async (quantity = 3) => (await api(0,"POST","food",{
  title:"QA meals", description:"Integration test", original_quantity:quantity, unit:"meal",
  expiry_datetime:new Date(Date.now()+36000000).toISOString(), location:"Test pickup",
})).data.id;
const request = async (id, i=2, qty=2, type="delivery") => (await api(i,"POST","requests",{
  food_id:id,type,requested_quantity:qty,delivery_address:"QA drop",
})).data.id;
async function race(label, actions) {
  const results = await Promise.all(actions.map(([i,method,path,body], k) =>
    api(i,method,path,body,18771+k,[200,201,400,403,409,422])));
  const codes = results.map(r => r.status);
  console.log(label,codes);
  assert.equal(codes.filter(c => c<300).length,1);
  return results.find(r => r.status<300).data;
}
const stock = async id => (await api(6,"GET","admin/foods/"+id)).data;
async function concurrent() {
  const id = await food();
  const requests = [await request(id),await request(id,3)];
  const accepted = await race("overlapping reservations",requests.map(r=>[6,"PATCH","admin/requests/"+r+"/accept",{}]));
  const winner = requests.find(r => r === (accepted.id ?? accepted.request?.id));
  assert.ok(winner);
  const b = winner === requests[0] ? 2 : 3;
  assert.equal(Number((await stock(id)).remaining_quantity),1);
  const assignment = await race("two volunteers",[4,5].map(v=>[v,"POST","deliveries/"+winner+"/accept",{}]));
  const v = ids.indexOf(assignment.volunteer_id);
  const pickup = (await api(0,"GET","requests/"+winner+"/donor-pickup-otp")).data.code;
  const pickupPath = "deliveries/"+assignment.id+"/confirm-pickup-otp";
  await race("concurrent pickup", [0,1].map(()=>[v,"POST",pickupPath,{otp:pickup}]));
  const otp = (await api(b,"GET","requests/"+winner+"/handover-otp")).data.code;
  await race("concurrent delivery", [0,1].map(()=>[v,"POST","deliveries/"+assignment.id+"/confirm-delivery-otp",{otp}]));
  const f = await stock(id);
  assert.deepEqual([+f.remaining_quantity,+f.reserved_quantity,+f.collected_quantity,+f.received_quantity],[1,0,2,2]);
  const id2 = await food(), r = await request(id2,2,2,"pickup");
  await api(0,"PATCH","requests/"+r+"/accept",{});
  const code = (await api(2,"GET","requests/"+r+"/handover-otp")).data.code;
  await race("cancel vs handover",[[2,"PATCH","requests/"+r+"/cancel",{}],[0,"POST","requests/"+r+"/confirm-handover-otp",{otp:code}]]);
  const after = await stock(id2);
  assert.equal(+after.remaining_quantity + +after.received_quantity,3);
  assert.equal(+after.reserved_quantity,0);
  const id3 = await food(), r3 = await request(id3);
  await api(0,"PATCH","requests/"+r3+"/accept",{});
  const d = (await api(6,"POST","admin/requests/"+r3+"/assign-volunteer",{volunteer_id:ids[4]})).data;
  await race("same assignment", [4,5].map(i=>[i,"POST","deliveries/"+d.id+"/accept-assignment",{}]));
  await race("duplicate cancellation", [2,0].map(i=>[i,"PATCH","requests/"+r3+(i?"/cancel":"/donor-cancel"),{}]));
  assert.equal(+(await stock(id3)).remaining_quantity,3);
}

async function chromeSessions() {
  const chrome = start(["--headless=new", "--remote-debugging-port=0", "--disable-background-networking",
    "--no-first-run", "--no-default-browser-check", "--disable-extensions", "--disable-background-timer-throttling",
    "--disable-renderer-backgrounding", "--user-data-dir="+join(root,"chrome"),"about:blank"],
    process.env.CHROME_BIN || "C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe");
  let url;
  chrome.stderr.on("data", chunk=>{ url ||= String(chunk).match(/ws:\/\/127\.0\.0\.1:\d+\/devtools\/browser\/[\w-]+/)?.[0]; });
  await until(()=>url,"Chrome test instance");
  const socket = new WebSocket(url);
  await new Promise(ok=>socket.onopen=ok);
  const sessions = new Map(), pending = new Map();
  let seq = 0;
  const send = (method,params={},sessionId)=>new Promise((resolve,reject)=>{
    pending.set(++seq,{resolve,reject});
    socket.send(JSON.stringify({id:seq,method,params,sessionId}));
  });
  socket.onmessage = ({data})=>{
    const {id,sessionId,method,params,result,error} = JSON.parse(data);
    if(id){
      const cb = pending.get(id);
      pending.delete(id);
      if(error) cb.reject(Error("Chrome protocol: "+error.code));
      else cb.resolve(result);
      return;
    }
    const tab=sessions.get(sessionId);
    if(!tab) return;
    if(method==="Runtime.exceptionThrown") tab.errors++;
    if(method==="Network.webSocketFrameError") console.log("WS frame error",tab.i);
    if(method==="Network.responseReceived" && params.response.status>=400 && params.response.url.startsWith(addr))
      console.log("Browser HTTP error",tab.i,params.response.status,new URL(params.response.url).pathname);
    if(method!=="Network.webSocketFrameReceived") return;
    try {
      const frame=JSON.parse(params.response.payloadData);
      if(frame.event.includes("subscription_succeeded")) tab.channels.push(frame.channel);
      if(frame.event.includes("BroadcastNotificationCreated")){
        const payload=JSON.parse(frame.data);
        tab.frames.push({id:payload.id,channel:frame.channel,type:payload.data?.type});
      }
    } catch {}
  };
  return Promise.all(accounts.map(async (u,i)=>{
    const {browserContextId}=await send("Target.createBrowserContext");
    const {targetId}=await send("Target.createTarget",{url:"about:blank",browserContextId});
    const {sessionId}=await send("Target.attachToTarget",{targetId,flatten:true});
    const call=(m,p)=>send(m,p,sessionId);
    const read=async expression=>{
      const response=await call("Runtime.evaluate",{expression,awaitPromise:true,returnByValue:true});
      if(response.exceptionDetails) throw Error("Browser script failed in context "+i);
      return response.result.value;
    };
    const go=path=>call("Page.navigate",{url:addr+path});
    const tab={i,frames:[],channels:[],errors:0,call,read,go};
    sessions.set(sessionId,tab);
    for(const domain of ["Page","Runtime","Network"]) await call(domain+".enable");
    await call("Network.setBlockedURLs",{urls:["*://fonts.googleapis.com/*","*://fonts.gstatic.com/*"]});
    return tab;
  }));
}
async function login(tab,i) {
  const count=tab.channels.length;
  await tab.go("/login");
  await until(()=>tab.read('!!document.querySelector("[data-testid=login-submit]")'),"login form "+i,30000);
  await tab.read('(()=>{const input=(name,v)=>{const el=document.querySelector("[data-testid=login-"+name+"]");Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,"value").set.call(el,v);el.dispatchEvent(new Event("input",{bubbles:true}))};input("email",'+JSON.stringify(accounts[i].email)+');input("password",'+JSON.stringify(password)+');document.querySelector("[data-testid=login-submit]").click()})()');
  await until(()=>tab.channels.length>count,"private channel "+i,30000);
  assert.equal(tab.channels.at(-1),"private-App.Models.User."+ids[i]);
  await until(()=>tab.read('!!document.querySelector("[data-testid=nav-notifications]")'),"dashboard "+i);
  return await tab.read("location.pathname");
}
async function realTime() {
  const reverb = () => start(["artisan","reverb:start","--host=127.0.0.1"]);
  let ws = reverb();
  const worker = () => start(["artisan","queue:work","database","--queue=notifications,default","--sleep=1","--tries=3","--backoff=1"]);
  let queue = worker();
  const tabs=await chromeSessions();
  console.log("Dashboard paths",await Promise.all(tabs.map((tab,i)=>login(tab,i))));
  assert.equal(ws.exitCode,null);
  for(const [i,id] of ids.entries()){
    const auth = n=>({socket_id:"1234.5678",channel_name:"private-App.Models.User."+n});
    await api(i,"POST","broadcasting/auth",auth(id));
    await api(i,"POST","broadcasting/auth",auth(ids[(i+1)%7]),18771,[403]);
  }
  console.log("Own and cross-channel checks passed for all 7");
  if (process.argv.includes("--registration")) return registrationUi(tabs);
  if (process.argv.includes("--ui")) return ui(tabs);
  const saved=async()=>Promise.all(tabs.map(async(_,i)=>(await api(i,"GET","notifications?per_page=50")).data));
  const seen = new Set();
  const badge=tab=>tab.read('Number(document.querySelector("[data-testid=notifications-badge]")?.innerText||0)');
  async function check(label,expected){
    const rows=await saved();
    const fresh=rows.flatMap((r,i)=>r.notifications.filter(n=>!seen.has(n.id)).map(n=>({i,id:n.id,type:n.type})));
    const start=Date.now();
    const recipients=[...new Set(fresh.map(n=>n.i))].sort();
    console.log(label,fresh.map(n=>ids[n.i]+":"+n.type).join(" "));
    assert.deepEqual(recipients,expected);
    await until(()=>fresh.every(n=>tabs[n.i].frames.some(f=>f.id===n.id)),label+" frames");
    for (const [i,tab] of tabs.entries()){
      const incoming=tab.frames.filter(f=>!seen.has(f.id));
      assert.deepEqual(incoming.map(f=>f.id).sort(),fresh.filter(n=>n.i===i).map(n=>n.id).sort());
      assert.ok(incoming.every(f=>f.channel==="private-App.Models.User."+ids[i]));
      await until(async()=>await badge(tab)===rows[i].unread_count,label+" unread "+i,5000);
    }
    console.log("DB, frames, badges agree within",Date.now()-start,"ms of DB check");
    fresh.forEach(n=>seen.add(n.id));
  }
  if(process.argv.includes("--alerts")){
    const runMonitor = name => execFileSync("php",["artisan",name],{env,stdio:"pipe"});
    const f = await food();
    const r = await request(f);
    await api(0,"PATCH","requests/"+r+"/accept",{});
    const d = (await api(6,"POST","admin/requests/"+r+"/assign-volunteer",{volunteer_id:ids[4]})).data.id;
    await check("assign for deadline",[0,2,4]);
    assert.equal(php("$n=$db->table('deliveries')->where('id',"+Number(d)+")->update(['acceptance_deadline_at'=>now()->subMinute()]);echo $n;"),1);
    await api(4,"POST","deliveries/"+d+"/accept-assignment",{},18771,[409]);
    runMonitor("notifications:monitor-operations");
    await check("deadline",[4,6]);
    runMonitor("donations:monitor-expiration");
    await check("near expiry",[0,6]);
    assert.equal(php("$n=$db->table('foods')->where('id',"+Number(f)+")->update(['expiry_datetime'=>now()->subMinute()]);echo $n;"),1);
    runMonitor("donations:monitor-expiration");
    await check("expired",[0,2,6]);
    runMonitor("notifications:monitor-operations");
    runMonitor("donations:monitor-expiration");
    await check("repeated monitors",[]);
    const activation="admin/donors/"+ids[1]+"/activation";
    const count=tabs[1].channels.length;
    await tabs[1].go("/notifications");
    await until(()=>tabs[1].channels.length>count,"donor B resubscribed");
    await until(()=>tabs[1].read('!!document.querySelector("[data-testid=notifications-page]")'),"donor B history");
    // Wait for the subscription's initial authenticated refresh to complete before revoking the token.
    await until(()=>tabs[1].read('performance.getEntriesByType("resource").filter(r=>r.name.includes("/api/notifications")&&r.responseEnd>0).length>=3'),"subscription synced");
    await sleep(1000);
    const previous=tabs[1].frames.length;
    for(const active of [false,true]){
      await api(6,"PATCH",activation,{active,version:active?2:1,reason:"QA change"});
      await api(1,"GET","auth/me",undefined,18771,[401,403]);
      const type=active?"donor_reactivated":"donor_deactivated";
      const event=php("$n=$db->table('notifications')->where('notifiable_id',"+ids[1]+")->where('data->type','"+type+"')->sole();echo json_encode($n->id);");
      if(!active){
        await until(()=>tabs[1].frames.some(item=>item.id===event),type).catch(e=>{
          console.log("Received account event types",tabs[1].frames.map(item=>item.type));
          throw e;
        });
        await until(()=>tabs[1].read('!localStorage.getItem("token")'),"revoked session closed");
      }
      assert.ok(tabs.every((t,i)=>i===1||t.frames.every(item=>item.id!==event)));
      console.log(type,ids[1],active?"stored while offline":"DB, private frame, revoked token verified");
    }
    assert.equal(tabs[1].frames.length-previous,1);
    await login(tabs[1],1);
    await until(async()=>await badge(tabs[1])===2,"two stored status notifications");
    assert.equal(tabs.reduce((n,t)=>n+t.errors,0),0);
    return;
  }
  const f=await food();
  const r=await request(f);
  await check("submit",[2]);
  await api(0,"PATCH","requests/"+r+"/accept",{});
  await check("decision",[2]);
  const d=(await api(6,"POST","admin/requests/"+r+"/assign-volunteer",{volunteer_id:ids[4]})).data.id;
  await check("assign",[0,2,4]);
  await api(4,"POST","deliveries/"+d+"/accept-assignment",{});
  await check("accepted",[0,2,4,6]);
  const pickup=(await api(0,"GET","requests/"+r+"/donor-pickup-otp")).data.code;
  await check("pickup ready",[0]);
  await api(4,"POST","deliveries/"+d+"/confirm-pickup-otp",{otp:pickup});
  await check("pickup",[0,2,4]);
  await api(4,"PATCH","deliveries/"+d+"/status",{status:"in_delivery"});
  await check("transit",[0,2]);
  const receipt=(await api(2,"GET","requests/"+r+"/handover-otp")).data.code;
  await api(4,"POST","deliveries/"+d+"/confirm-delivery-otp",{otp:receipt});
  await check("delivered",[0,2,4]);
  const r2=await request(await food(),3);
  await check("submit B",[3]);
  await api(0,"PATCH","requests/"+r2+"/reject",{reason:"QA"});
  await check("reject B",[3]);
  const r3=await request(await food(),3);
  await api(0,"PATCH","requests/"+r3+"/accept",{});
  await api(6,"POST","admin/requests/"+r3+"/assign-volunteer",{volunteer_id:ids[5]});
  await check("assignment B",[0,3,5]);
  await api(3,"PATCH","requests/"+r3+"/cancel",{});
  await check("cancel B",[0,3,5]);
  const f4=await food();
  const r4=await request(f4,3,2,"pickup");
  await api(6,"PATCH","admin/requests/"+r4+"/accept",{});
  await check("admin approval + self pickup ready",[0,3]);
  const cr=(await api(0,"POST","food/"+f4+"/cancellation-request",{reason:"QA available portion"})).data;
  await check("cancellation review",[6]);
  await api(6,"PATCH","admin/cancellation-requests/"+cr.id+"/review",{decision:"approve_available_only",reason:"QA preserve reservation"});
  await check("partial cancellation",[0]);
  const c=(await api(3,"GET","requests/"+r4+"/handover-otp")).data.code;
  await api(0,"POST","requests/"+r4+"/confirm-handover-otp",{otp:c});
  await check("self pickup",[0,3]);
  const after=await stock(f4);
  assert.deepEqual([+after.original_quantity,+after.received_quantity,+after.cancelled_quantity],[3,2,1]);
  const target=tabs[2];
  await target.go("/notifications");
  await until(()=>target.read('!!document.querySelector("[data-testid=notif-history-list]")'),"history");
  await target.read('document.querySelector("[data-testid=notif-page-mark-all]").click()');
  await until(async()=>await badge(target)===0 && !(await saved())[2].unread_count,"read-all");
  console.log("Reload and mark-all-read OK");
  queue.kill();
  await sleep(400);
  const delayed=await request(await food());
  assert.equal((await saved())[2].unread_count,1);
  assert.equal(await badge(target),0);
  queue=worker();
  await check("delayed worker",[2]);
  const before=target.channels.length;
  ws.kill();
  await sleep(1200);
  await api(0,"PATCH","requests/"+delayed+"/reject",{reason:"Offline"});
  assert.equal((await saved())[2].unread_count,2);
  ws=reverb();
  await until(()=>target.channels.length>before,"reconnected",32000);
  await until(async()=>await badge(target)===2,"offline restored");
  console.log("Reverb reconnected; offline record and badge restored");
  await target.read('fetch("/api/auth/logout",{method:"POST",headers:{Authorization:"Bearer "+localStorage.getItem("token"),Accept:"application/json"}}).then(()=>localStorage.removeItem("token"))');
  await login(target,3);
  const previous=target.frames.length;
  await request(await food());
  await sleep(2400);
  assert.equal(target.frames.length,previous);
  assert.equal(await badge(target),(await saved())[3].unread_count);
  console.log("Account switch, previous recipient excluded");
  assert.equal(tabs.reduce((n,t)=>n+t.errors,0),0);
}

async function ui(tabs) {
  const donor=tabs[0], ben=tabs[2], volunteer=tabs[4], admin=tabs[6];
  const select = id => 'document.querySelector("[data-testid='+id+']")';
  const has = (tab,id)=>until(()=>tab.read("!!"+select(id)),id);
  const click=async(tab,id)=>{ await has(tab,id); await until(()=>tab.read("!"+select(id)+".disabled"),"enabled "+id); await tab.read(select(id)+".click()"); };
  const enter=async(tab,id,v,expr=select(id))=>{
    await until(()=>tab.read("!!"+expr),id);
    await tab.read('(()=>{let el='+expr+';Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el),"value").set.call(el,'+JSON.stringify(v)+');el.dispatchEvent(new Event(el.tagName==="SELECT"?"change":"input",{bubbles:true}))})()');
  };
  const title="Browser QA "+ids[0];
  await donor.go("/restaurant/listings");
  await until(()=>donor.read('location.pathname==="/restaurant/listings"'),"listings");
  await click(donor,"add-food-btn");
  await click(donor,"food-save");
  await has(donor,"food-title-error");
  await enter(donor,"food-title",title);
  await enter(donor,"food-desc","Fresh meal");
  const cat=(await api(0,"GET","food/categories")).data.categories.find(c=>c.meal_based);
  await enter(donor,"food-category",String(cat.category_id));
  await enter(donor,"food-qty","3");
  await enter(donor,"food-expiry",new Date(Date.now()+86400000).toISOString().slice(0,16));
  await enter(donor,"food-loc","QA location");
  await click(donor,"food-save");
  const id=await until(async()=> (await api(0,"GET","food/mine")).data.find(f=>f.title===title)?.id,"donation");
  console.log("UI created donation",id);
  await ben.go("/food/"+id);
  await click(ben,"req-type-delivery");
  await enter(ben,"req-address","Test drop");
  await enter(ben,"quantity","2",'document.querySelector("input[type=number][max]")');
  await click(ben,"req-submit");
  await has(ben,"requests-list");
  const r=(await api(0,"GET","requests/restaurant")).data.find(item=>item.food_id===id).id;
  await donor.go("/restaurant/requests");
  await click(donor,"accept-"+r);
  await until(async()=>+(await stock(id)).reserved_quantity===2,"reserved");
  console.log("UI request approved",r);
  await admin.go("/admin/deliveries");
  const row='[...document.querySelectorAll("[data-testid=unassigned-deliveries] > div > div")].find(x=>x.innerText.includes("#'+r+' ·"))';
  await until(()=>admin.read("!!"+row),"unassigned request");
  await admin.read(row+'.querySelector("button").click()');
  await enter(admin,"suggestions",String(ids[4]),row+'.querySelector("select")');
  await admin.read(row+'.querySelector("button").click()');
  const d=await until(async()=> (await api(4,"GET","deliveries/mine")).data.find(item=>item.request_id===r)?.id,"assigned");
  console.log("UI assigned delivery",d);
  await volunteer.go("/volunteer/mine");
  await has(volunteer,"mine-"+d);
  await volunteer.read(select("mine-"+d)+'.querySelector("button.ikram-btn-primary").click()');
  await has(volunteer,"vol-pickup-otp-input-"+d);
  await donor.go("/restaurant/requests");
  await click(donor,"donor-show-pickup-otp-"+r);
  await has(donor,"donor-pickup-otp-code-"+r);
  await enter(volunteer,"vol-pickup-otp-input-"+d,await donor.read(select("donor-pickup-otp-code-"+r)+".textContent.trim()"));
  await click(volunteer,"vol-pickup-otp-submit-"+d);
  await has(volunteer,"vol-delivery-otp-input-"+d);
  console.log("UI confirmed pickup");
  await ben.go("/my-requests");
  await click(ben,"show-delivery-otp-"+r);
  await has(ben,"delivery-otp-"+r);
  await enter(volunteer,"vol-delivery-otp-input-"+d,await ben.read(select("delivery-otp-"+r)+".textContent.trim()"));
  await click(volunteer,"vol-delivery-otp-submit-"+d);
  await until(async()=>+(await stock(id)).received_quantity===2,"UI receipt");
  assert.equal(+(await stock(id)).remaining_quantity,1);
  console.log("UI completed and inventory correct");
  assert.equal(tabs.reduce((n,t)=>n+t.errors,0),0);
}

async function registrationUi(tabs) {
  const donor = tabs[1], admin = tabs[6];
  const suffix = randomBytes(6).toString("hex");
  const email = "donor-"+suffix+"@example.test";
  const phone = "+9677"+String(Number.parseInt(suffix.slice(0,7),16) % 90000000+10000000);
  const png = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aE1sAAAAASUVORK5CYII=";
  const byTestId = id => '[data-testid="'+id+'"]';
  const node = selector => "document.querySelector("+JSON.stringify(selector)+")";
  const exists = (tab,selector) => until(()=>tab.read("!!"+node(selector)),selector);
  const click = async(tab,selector)=>{
    await exists(tab,selector);
    await until(()=>tab.read("!"+node(selector)+".disabled"),"enabled "+selector);
    await tab.read(node(selector)+".click()");
  };
  const fill = async(tab,selector,value)=>{
    await exists(tab,selector);
    await tab.read('(()=>{const el='+node(selector)+'; Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el),"value").set.call(el,'+JSON.stringify(value)+'); el.dispatchEvent(new Event(el.tagName==="SELECT"?"change":"input",{bubbles:true}));})()');
  };
  await donor.read('fetch("/api/auth/logout",{method:"POST",headers:{Authorization:"Bearer "+localStorage.getItem("token"),Accept:"application/json"}}).then(()=>localStorage.removeItem("token"))');
  await donor.go("/register");
  await click(donor,byTestId("role-restaurant"));
  for (const [field,value] of Object.entries({name:"Browser QA Donor",email,phone,password,"password-confirmation":password})) {
    await fill(donor,byTestId("register-"+field),value);
  }
  const consent=byTestId("register-terms-checkbox");
  assert.equal(await donor.read(node(consent)+".checked"),false);
  await click(donor,consent);
  await click(donor,byTestId("register-submit"));
  await until(()=>donor.read(`!!document.querySelector(\x27[data-testid="donor-organization-form"], [data-testid="register-error"]\x27)`),"registration response");
  assert.equal(await donor.read("document.querySelector("+JSON.stringify(byTestId("register-error"))+")?.textContent || null"),null);
  await exists(donor,byTestId("donor-organization-form"));
  assert.equal(await donor.read("location.pathname"),"/donor/registration");
  assert.equal(await donor.read("localStorage.getItem('token')"),null);

  for(const [name,value] of Object.entries({
    org_name:"QA Bakery "+suffix, donor_type:"bakery", commercial_lic:"QA-"+suffix, address:"QA text address",
    contact_person:"QA Contact", national_id:"1234567890", phone_number:phone,
  })) await fill(donor,'[name="'+name+'"]',value);
  const form=node(byTestId("donor-organization-form"));
  assert.equal(await donor.read(form+".checkValidity()"),false);
  for(const name of ["registration_document","identity_front","identity_back"]){
    const input=node('[name="'+name+'"]');
    await donor.read('(()=>{let input='+input+';let transfer=new DataTransfer();transfer.items.add(new File([Uint8Array.from(atob('+JSON.stringify(png)+'),x=>x.charCodeAt(0))],"document.png",{type:"image/png"}));input.files=transfer.files;input.dispatchEvent(new Event("change",{bubbles:true}));})()');
  }
  assert.equal(await donor.read(form+".checkValidity()"),true);
  await click(donor,byTestId("donor-organization-form")+' button[type="submit"]');
  const status=byTestId("donor-status");
  await exists(donor,status+'[data-review-status="pending"]');
  const donorId=php("$u=App\\Models\\User::where('email','"+email+"')->sole();echo $u->id;");

  async function enterLogin(){
    await donor.go("/login");
    await fill(donor,byTestId("login-email"),email);
    await fill(donor,byTestId("login-password"),password);
    await click(donor,byTestId("login-submit"));
  }
  await enterLogin();
  await exists(donor,status+'[data-review-status="pending"]');
  assert.equal(await donor.read("localStorage.getItem('token')"),null);
  console.log("Completed organization form with three documents and text address. Pending login rejected.");

  await admin.read('localStorage.setItem("lang","en")');
  await admin.go("/admin/donors/"+donorId);
  await exists(admin,status+'[data-review-status="pending"]');
  assert.ok(await admin.read('document.body.innerText.includes("QA text address")'));
  await until(()=>admin.read('document.querySelectorAll("button[aria-label^=Preview]").length===3'),"all three preview buttons");
  await admin.read('[...document.querySelectorAll("button[aria-label^=Preview]")].forEach(button=>button.click())');
  await until(()=>admin.read('[...document.querySelectorAll("img[src^=blob]")].filter(img=>img.complete && img.naturalWidth>0).length===3'),"all three private documents rendered");
  await until(()=>admin.read('[...document.querySelectorAll("button")].find(button=>button.textContent.trim()==="Approve registration")?.click() ?? !!document.querySelector("dialog[open]")'),"approval dialog");
  await click(admin,'dialog[open] button[type="submit"]');
  await exists(admin,status+'[data-review-status="approved"]');
  await enterLogin();
  await until(()=>donor.read('location.pathname==="/restaurant" && !!localStorage.getItem("token")'),"approved account dashboard");
  await until(async()=>Number(await donor.read("document.querySelector("+JSON.stringify(byTestId("notifications-badge"))+")?.textContent"))>=1,"stored approval notification");
  assert.equal(tabs.reduce((n,t)=>n+t.errors,0),0);
  await until(()=>php("echo $db->table('jobs')->count();")===0,"approval broadcast queue drained",30000);
  assert.equal(php("echo $db->table('failed_jobs')->count();"),0);
  console.log("Admin previewed three documents, approved the application, and the donor signed in with the same credentials and saw the approval notification.");
  console.log("Approval broadcast queue drained without failed jobs.");
}

try {
  console.log("QA IDs",ids);
  for(const port of [18771,18772]){
    const server = start(["-S","127.0.0.1:"+port,"-t","public"]);
    await until(async()=>server.exitCode===null && await fetch("http://127.0.0.1:"+port+"/api/terms/current").then(r=>r.ok).catch(()=>false),"API");
    assert.equal((await api(0,"GET","auth/me",undefined,port)).data.id, ids[0]);
  }
  if (process.argv.includes("--browser")) await realTime();
  else await concurrent();
  console.log("PASS");
} catch(e) {
  console.error(e.status ? ("Process failure "+e.status+" "+String(e.stderr).match(/SQLSTATE\[\w+\]|[a-zA-Z]+Exception/g)) : e.message);
  process.exitCode=1;
} finally {
  for (const p of clients.reverse()) if (p.exitCode===null) p.kill();
}
