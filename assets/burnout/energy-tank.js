/* Energy Tank (Burnout campaign), from Nic's approved handover of 7 Dec 2026 (website/app.js).
   Changes from the handover: the anonymous funnel events and check-in saving below, and the free
   Wellbeing Profile button opens the live page instead of the sample walkthrough, and the
   "Private preview" bar with its funnel overview is gone (June, 8 Dec 2026). Also from June,
   8 Dec: "Copy my step" sits in the green box, and the topic question and the Profile box have
   their own screen (s-more) after the three tools. Everything else is unchanged. Original: References/June - Energy Tank Handover - 2026-12-07. */

/* ---------- funnel events ----------
   Only the step reached is sent, to GA4 and Clarity: never the tank level, answers, reflection,
   chosen step, restart note or topic choices (handover note 3; privacy policy §12).
   Proposed stages from handover note 4, plus "started" to see how many leave on the first screen
   and "more_viewed" for how many reach the topic question and the Profile box.
   once: count a step a single time per page load (going back and forward is not a second completion). */
const trackedOnce = new Set();
function track(name, params, onceKey){
  if(onceKey){ if(trackedOnce.has(onceKey)) return; trackedOnce.add(onceKey); }
  try{ if(typeof gtag==='function') gtag('event', name, params||{}); }catch(e){}
  try{ if(typeof clarity==='function') clarity('event', name); }catch(e){}
}
// For an event sent just before leaving the page: continue once GA4 has the hit, or after 1 s if it is blocked.
function trackThenGo(name, params, next){
  let gone=false; const leave=()=>{ if(!gone){ gone=true; next(); } };
  setTimeout(leave, 1000);
  track(name, Object.assign({}, params, { event_callback:leave, event_timeout:1000 }));
}

/* ---------- anonymous check-in saving (June, 8 Dec 2026) ----------
   Nothing is saved until "Lock it in". Then the tank level, the four answers and how the step was
   chosen go to api/energy-tank.php, and the same row is updated as the visitor opens tools, picks
   topics (with the optional "Something else" text) or opens the Wellbeing Profile. Never sent: the
   wording of a step they wrote or changed, the restart note, or anything that identifies them.
   The row's id/token lives only in this page's memory; "Start the check-in again" starts a new row.
   Keys must match api/energy-tank.php. */
const IDEA_KEYS = {
  'I’ll check what appointments my GP has available this week.':'gp',
  'I’ll choose one non-urgent task to put off today and let anyone who’s waiting on it know.':'defer_task',
  'I’ll take a short break away from my work messages after lunch today.':'lunch_break',
  'Before I finish work today, I’ll write a list of things that I need to do tomorrow morning, and then I will close my computer.':'tomorrow_list',
  'I’ll ask someone I trust for ten minutes to talk through what’s been hard in my life.':'talk_trusted',
  'After I finish work today, when I wash my hands, I will take a moment to notice the sensation, the sounds, and the feelings of the water on my hands.':'wash_hands',
  'When I make my next tea or coffee, I’ll pause and notice the warmth of the cup in my hands.':'warm_cup',
  'Before I say yes to another job, I’ll say, “Let me check what I can manage and get back to you.”':'check_capacity',
  'Tomorrow morning, I’ll ask which of two competing jobs needs to come first.':'ask_priority',
  'Tomorrow, I’ll ask for help with one specific part of a job.':'ask_help',
  'Before bed tonight, I’ll leave one short reminder for tomorrow and put the notebook aside.':'bedtime_reminder',
  'This week I’ll arrange a short walk or a catch-up with someone I enjoy spending time with.':'walk_catchup',
  'Before starting a job that feels too big, I’ll write down just the first action and start there.':'first_action'
};
// Same order as FEEDBACK further down.
const FEEDBACK_KEYS = ['switching_off','sleeping','rumination','too_much','boundaries','frustration','motivation','relationships','money','time_for_self','life_change','other'];
// Campaign tags from this visit's own address (the Meta ad), not the 90-day first-touch cookie.
const VISIT_UTM = (()=>{
  const p=new URLSearchParams(location.search), o={};
  for(const k of ['utm_source','utm_medium','utm_campaign','utm_content']){ const v=p.get(k); if(v) o[k]=v.slice(0,255); }
  return o;
})();
function newCheckin(){ return { id:null, token:null, queue:Promise.resolve(), step:null, usedIdea:null, ideasShown:1, tools:new Set(), profile:false, otherTimer:null }; }
let checkin = newCheckin();
function ideaKey(text){ return IDEA_KEYS[text] || 'unlisted'; }
// How the step was chosen, worked out when it is locked in: the wording itself is never sent.
function stepChoice(){
  if(suggestions().includes(state.committed)) return { source:'suggestion', key:ideaKey(state.committed) };
  if(checkin.usedIdea) return { source:'edited', key:ideaKey(checkin.usedIdea) };
  return { source:'own', key:null };
}
// Sends the check-in's whole current state. Requests go one at a time, so the first one's id/token
// is known before the next and a later state never arrives before an earlier one.
function saveCheckin(keepalive){
  const c = checkin;
  if(!c.step) return Promise.resolve();
  const other = state.feedback.includes(FEEDBACK_KEYS.indexOf('other'));
  const data = Object.assign({
    tank:state.tank, answers:state.answers.slice(), step_source:c.step.source, step_suggestion:c.step.key,
    ideas_shown:c.ideasShown, tools:[...c.tools], topics:state.feedback.map(i=>FEEDBACK_KEYS[i]),
    topic_other: other ? state.feedbackOther.slice(0,500) : '', profile_clicked:c.profile
  }, VISIT_UTM);
  const send = ()=>fetch('/api/energy-tank.php', {
      method:'POST', headers:{'Content-Type':'application/json'}, credentials:'same-origin', keepalive:!!keepalive,
      body:JSON.stringify(Object.assign(c.id ? { id:c.id, token:c.token } : {}, data))
    }).then(r=>r.ok ? r.json() : null).then(d=>{ if(d && d.id && d.token){ c.id=d.id; c.token=d.token; } }).catch(()=>{});
  c.queue = c.queue.then(send, send);
  return c.queue;
}
// "Something else" text is saved a moment after typing stops, or straight away if the page is left.
function saveOtherSoon(){
  clearTimeout(checkin.otherTimer);
  checkin.otherTimer = setTimeout(()=>{ checkin.otherTimer=null; saveCheckin(); }, 1200);
}
// Cancels a pending "Something else" save; true if one was pending. Used before saving anyway.
function cancelOtherSave(){
  if(checkin.otherTimer===null) return false;
  clearTimeout(checkin.otherTimer); checkin.otherTimer=null; return true;
}
function flushOther(keepalive){ if(cancelOtherSave()) saveCheckin(keepalive); }

const state = { tank:50, answers:Array(4).fill(null), stepText:'', committed:'', ideaIndex:0, feedback:[], feedbackOther:'' };
const QUESTIONS = [
  { q:"When you wake up on a workday, how do you feel?", dim:"Running on empty",
    o:["Ready to go","A bit flat","Already tired","Like I can't face it"] },
  { q:"How do you feel about work that used to matter to you?", dim:"Caring less",
    o:["I still care about it","I care a bit less than I did","I'm going through the motions","I've stopped caring"] },
  { q:"How's your sleep been?", dim:"Sleep isn't refilling you",
    o:["Mostly restful","Hit and miss","Tired, but I can't sleep well","Exhausted no matter how much I sleep"] },
  { q:"How long have you felt like this?", dim:null,
    o:["I'm feeling okay","A couple of weeks","A few months","Longer than I can remember"] }
];

/* ---------- tank ---------- */
const range = document.getElementById('tankRange');
const label = document.getElementById('tankLabel');
let phase = 0;
const lessMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
function tankWord(v){ return v<12?'Empty':v<35?'Running low':v<60?'Getting by':v<85?'Mostly full':'Full'; }
function drawWave(){
  const v = state.tank, top = 14, h = 212;
  const y = top + h*(1 - v/100);
  const amp = v>2 && v<98 ? 5 : 0;
  let d = `M0 ${y}`;
  for(let x=0;x<=150;x+=5){ d += ` L${x} ${y + Math.sin((x/150)*Math.PI*2 + phase)*amp}`; }
  d += ` L150 240 L0 240 Z`;
  document.getElementById('wave').setAttribute('d', d);
  if (!lessMotion.matches && document.getElementById('s-tank').classList.contains('active')) phase += 0.06;
  requestAnimationFrame(drawWave);
}
function setTank(v){
  state.tank = +v; label.textContent = tankWord(state.tank);
  range.setAttribute('aria-valuetext', label.textContent + ', ' + state.tank + '%');
  const low = state.tank < 35;
  document.getElementById('g1').setAttribute('stop-color', low ? '#e3b25c' : '#6cb33f');
  document.getElementById('g2').setAttribute('stop-color', low ? '#d99a3e' : '#1f6b6b');
}
range.addEventListener('input', e => setTank(e.target.value));
setTank(50); drawWave();


const el=id=>document.getElementById(id);
let qi=0;
function focusHeading(id){
  const heading=el('s-'+id).querySelector('h1,h2');
  heading.tabIndex=-1;
  heading.focus({preventScroll:true});
  window.scrollTo(0,0);
}
function show(id){
  document.querySelectorAll('.screen').forEach(s=>s.classList.remove('active'));
  el('s-'+id).classList.add('active');
  focusHeading(id);
}
function go(id,i){
  if(id==='q'&&i===0)track('energy_tank_started',{},'started');
  if(id==='shift'||id==='note'||id==='breath'){
    track('energy_tank_tool_opened',{tool:id},'tool_'+id);
    if(!checkin.tools.has(id)){checkin.tools.add(id);saveCheckin();}
  }
  if(id==='q'){qi=i;renderQ();}
  if(id==='reflect')renderReflect();
  if(id==='step')renderStep();
  if(id==='more'){
    track('energy_tank_more_viewed',{},'more_viewed');
    renderFeedback();
  }
  if(id==='done'){
    el('cText').textContent=state.committed;
    el('copyStatus').textContent='';
    el('copyFallback').hidden=true;
    el('copyFallback').value='';
  }
  if(id!=='breath')resetBreath();
  if(id!=='shift')stopShift();
  show(id);
  if(id==='done')el('s-done').querySelectorAll('.tool-scene').forEach(art=>replayScene(art));
}
function qBack(){if(qi===0)show('tank');else go('q',qi-1);}
function renderQ(){
  const Q=QUESTIONS[qi];
  el('progress').textContent='Question '+(qi+1)+' of '+QUESTIONS.length;
  el('dots').innerHTML=QUESTIONS.map((_,i)=>i<=qi?'<span class="on"></span>':'<span></span>').join('');
  el('qText').textContent=Q.q;
  el('qOpts').innerHTML=Q.o.map((t,i)=>`<button type="button" class="opt ${state.answers[qi]===i?'sel':''}" onclick="answer(${i})">${t}</button>`).join('');
}
function answer(i){
  if(state.answers[qi]!==i)state.ideaIndex=0;
  state.answers[qi]=i;
  if(qi<QUESTIONS.length-1)go('q',qi+1);
  else{track('energy_tank_checkin_complete',{},'checkin_complete');go('reflect');}
}
function renderReflect(){
  const [morning,work,sleep,duration]=state.answers;
  const noticed=[];
  if(morning>=2)noticed.push('workday mornings feel hard');
  if(work>=2)noticed.push('work that mattered feels different now');
  if(sleep>=2)noticed.push('sleep hasn’t felt restorative');
  const last=['',' You’ve noticed this over the past couple of weeks.',' You’ve been feeling this way for a few months.',' You’ve been feeling this way for a long time.'][duration]||'';
  el('rBody').textContent=(noticed.length
    ?'From your answers, '+(typeof Intl.ListFormat==='function'?new Intl.ListFormat('en-AU').format(noticed):noticed.join('; '))+'.'
    :state.tank<35?'Your tank feels low right now. You don’t need to know why to take one small step.':'You can use this check-in to notice what takes energy and what gives some back.')+last;
}
function firstSuggestion(){
  const [morning,work,sleep,duration]=state.answers;
  if(duration>=2&&(sleep>=2||morning>=2||work>=2||state.tank<35))return 'I’ll check what appointments my GP has available this week.';
  if(work>=2||morning>=3)return 'I’ll ask someone I trust for ten minutes to talk through what’s been hard in my life.';
  if(morning>=2||state.tank<35)return 'I’ll choose one non-urgent task to put off today and let anyone who’s waiting on it know.';
  if(sleep>=2)return 'Before I finish work today, I’ll write a list of things that I need to do tomorrow morning, and then I will close my computer.';
  return 'I’ll take a short break away from my work messages after lunch today.';
}
const EXTRA_IDEAS = [
  "After I finish work today, when I wash my hands, I will take a moment to notice the sensation, the sounds, and the feelings of the water on my hands.",
  "When I make my next tea or coffee, I’ll pause and notice the warmth of the cup in my hands.",
  "Before I say yes to another job, I’ll say, “Let me check what I can manage and get back to you.”",
  "Tomorrow morning, I’ll ask which of two competing jobs needs to come first.",
  "Tomorrow, I’ll ask for help with one specific part of a job.",
  "Before bed tonight, I’ll leave one short reminder for tomorrow and put the notebook aside.",
  "This week I’ll arrange a short walk or a catch-up with someone I enjoy spending time with.",
  "Before starting a job that feels too big, I’ll write down just the first action and start there."
];
function suggestions(){
  const first=firstSuggestion();
  const options=[
    'I’ll choose one non-urgent task to put off today and let anyone who’s waiting on it know.',
    'I’ll take a short break away from my work messages after lunch today.',
    'Before I finish work today, I’ll write a list of things that I need to do tomorrow morning, and then I will close my computer.',
    'I’ll ask someone I trust for ten minutes to talk through what’s been hard in my life.',
    ...EXTRA_IDEAS
  ];
  return [first,...options.filter(idea=>idea!==first)];
}
function suggestion(){return suggestions()[state.ideaIndex];}
function showSuggestion(){
  const idea=suggestion();
  el('suggestion').textContent=idea;
  el('myStep').placeholder='For example: '+idea;
}
function anotherIdea(){
  state.ideaIndex=(state.ideaIndex+1)%suggestions().length;
  checkin.ideasShown++;
  showSuggestion();
  el('ideaStatus').textContent='';
}
function renderStep(){
  showSuggestion();
  el('myStep').value=state.stepText;
  el('ideaStatus').textContent='';
  updateStep();
}
function updateStep(){
  state.stepText=el('myStep').value;
  el('lockBtn').disabled=!state.stepText.trim();
}
function useIdea(){
  el('myStep').value=suggestion();
  checkin.usedIdea=suggestion();
  updateStep();
  el('ideaStatus').textContent='Suggestion added to My step. You can change it there.';
}
function lockStep(){
  updateStep();
  if(!state.stepText.trim())return;
  state.committed=state.stepText.trim();
  track('energy_tank_step_chosen',{},'step_chosen');
  checkin.step=stepChoice();
  saveCheckin();
  go('done');
}
async function copyCommit(){
  try{
    await navigator.clipboard.writeText(state.committed);
    el('copyStatus').textContent='Copied.';
  }catch{
    const box=el('copyFallback');
    box.hidden=false;box.value=state.committed;box.focus();box.select();
    el('copyStatus').textContent='Your step is selected. Use your device’s Copy command.';
  }
}
function restart(){
  flushOther();checkin=newCheckin();
  resetSwitchTools();
  state.answers.fill(null);
  state.stepText='';state.committed='';state.ideaIndex=0;state.feedback=[];state.feedbackOther='';
  el('myStep').value='';el('cText').textContent='';el('copyFallback').value='';
  document.querySelectorAll('details').forEach(x=>x.open=false);
  range.value=50;setTank(50);show('tank');
}
const FEEDBACK=["Switching off after work", "Sleeping better", "Thoughts that keep going round", "Having too much to do", "Saying no or setting boundaries", "Handling frustration", "Finding motivation", "Relationships and difficult conversations", "Money worries", "Making time for yourself", "Managing a change in your life", "Something else"];
const FEEDBACK_LIMIT=3;
function renderFeedback(){
  el('feedbackChoices').innerHTML=FEEDBACK.map((label,i)=>`<button type="button" class="feedback-choice" id="feedback-${i}" aria-pressed="${state.feedback.includes(i)}" onclick="pickFeedback(${i})">${label}</button>`).join('');
  el('feedbackOther').value=state.feedbackOther;
  updateFeedback();
}
function updateFeedback(message=''){
  for(let n=0;n<FEEDBACK.length;n++)el('feedback-'+n).setAttribute('aria-pressed',String(state.feedback.includes(n)));
  el('feedbackOtherWrap').hidden=!state.feedback.includes(FEEDBACK.indexOf('Something else'));
  const count=state.feedback.length;
  el('feedbackStatus').textContent=message || (count+' of '+FEEDBACK_LIMIT+' selected. Your choices are saved anonymously.');
}
function pickFeedback(i){
  if(!Number.isInteger(i)||i<0||i>=FEEDBACK.length)return;
  if(state.feedback.includes(i))state.feedback=state.feedback.filter(n=>n!==i);
  else if(state.feedback.length<FEEDBACK_LIMIT)state.feedback.push(i);
  else{updateFeedback('You’ve selected three topics. Remove one before choosing another.');return;}
  updateFeedback();
  cancelOtherSave();saveCheckin();
}
function openTalk(){if(shiftTimer!==null)stopShift(true);if(breathTimer!==null)pauseBreath();el('talk').showModal();}
const breathPatterns={box:[['Breathe in',4,0,1],['Hold',4,1,1],['Breathe out',4,1,0],['Hold',4,0,0]],exhale:[['Breathe in',4,0,1],['Breathe out',6,1,0]]};
let shiftTimer=null,shiftUntil=0,breathTimer=null,breathSince=0,breathTime=0,breathMode='box';
function replayScene(art){
  if(lessMotion.matches)return;
  art.style.animation='none';void art.offsetWidth;art.style.removeProperty('animation');
}
function replayToolScene(button){replayScene(button.previousElementSibling);}
function tickShift(){
  const left=Math.max(0,Math.ceil((shiftUntil-performance.now())/1000));
  el('shiftCount').textContent=left;
  if(!left){
    clearInterval(shiftTimer);shiftTimer=null;
    el('shiftButton').textContent='Start another minute';
    el('shiftStatus').textContent='Time’s up. Notice what it felt like to step away.';
  }
}
function stopShift(manual=false){
  if(shiftTimer!==null)clearInterval(shiftTimer);
  shiftTimer=null;
  el('shiftCount').textContent='60';
  el('shiftStatus').textContent=manual?'Timer stopped.':'Try it with or without the timer.';
  el('shiftButton').textContent='Start one minute';
}
function toggleShift(){
  if(shiftTimer!==null){stopShift(true);return;}
  shiftUntil=performance.now()+60000;
  el('shiftButton').textContent='Stop timer';
  el('shiftStatus').textContent='Timer running.';
  shiftTimer=setInterval(tickShift,150);tickShift();
}
function renderPark(){
  const task=el('parkTask').value.trim(), next=el('parkNext').value.trim();
  el('parkNote').textContent=task&&next?'Next time I’ll open '+task+' and start by '+next+'.':'';
  el('parkPreview').hidden=!task||!next;
  el('parkCopy').disabled=!task||!next;
  el('parkFallback').hidden=true;el('parkFallback').value='';
  el('parkStatus').textContent='';
}
async function copyPark(){
  const note=el('parkNote').textContent;if(!note)return;
  try{
    await navigator.clipboard.writeText(note);
    el('parkStatus').textContent='Restart note copied.';
  }catch{
    const box=el('parkFallback');box.hidden=false;box.value=note;box.focus();box.select();
    el('parkStatus').textContent='Your note is selected. Use your device’s Copy command.';
  }
}
function clearBreath(){
  if(breathTimer!==null)clearInterval(breathTimer);
  breathTimer=null;
}
function breathState(phase,count,scale){
  if(el('breathPhase').textContent!==phase)el('breathPhase').textContent=phase;
  if(el('breathCount').textContent!==count)el('breathCount').textContent=count;
  if(scale!==null)el('breathShape').style.setProperty('--breath-scale',.77+.30*scale);
}
function resetBreath(manual=false){
  clearBreath();breathTime=0;
  breathState(manual?'Stopped. Breathe at your own pace.':'Ready when you are','',0);
  el('breathStart').textContent='Start';
  el('breathStop').disabled=true;
  if(manual)el('breathStart').focus();
}
function chooseBreath(mode){
  breathMode=mode;resetBreath();
  for(const [name,id] of [['box','breathBox'],['exhale','breathExhale']]){
    el(id).classList.toggle('sel',mode===name);
    el(id).setAttribute('aria-pressed',String(mode===name));
  }
  el('breathShape').classList.toggle('exhale',mode==='exhale');
  el('breathInstructions').textContent=mode==='box'?'Four equal counts: breathe in, hold, breathe out, hold. If the holds don’t feel comfortable, try 4 in, 6 out instead.':'Breathe in gently for four and out for six, without a hold.';
}
function tickBreath(){
  const list=breathPatterns[breathMode],cycle=list.reduce((acc,p)=>acc+p[1],0);
  let pos=((breathTime+performance.now()-breathSince)/1000)%cycle;
  for(const [phase,seconds,from,to] of list){
    if(pos<seconds){breathState(phase,String(Math.ceil(seconds-pos)),from+(to-from)*(pos/seconds));return;}
    pos-=seconds;
  }
}
function pauseBreath(){
  if(breathTimer===null)return;
  breathTime+=performance.now()-breathSince;clearBreath();
  breathState('Paused. Breathe at your own pace.','',null);
  el('breathStart').textContent='Resume';
}
function toggleBreath(){
  if(breathTimer!==null){pauseBreath();return;}
  breathSince=performance.now();
  breathTimer=setInterval(tickBreath,100);tickBreath();
  el('breathStart').textContent='Pause';el('breathStop').disabled=false;
}
function resetSwitchTools(){
  stopShift();chooseBreath('box');
  el('parkTask').value='';el('parkNext').value='';renderPark();
}
document.addEventListener('visibilitychange',()=>{
  if(!document.hidden)return;
  if(breathTimer!==null)pauseBreath();
  if(shiftTimer!==null)stopShift(true);
});
el('s-done').querySelectorAll('.tool-scene').forEach(art=>{art.style.animation='none';});

/* ---------- live Wellbeing Profile handoff ----------
   Replaces the handover's sample walkthrough (handover note 2). It's a plain link, so it still works
   if this script fails. A normal click waits (at most about 1.5 s) for the GA4 hit and the saved
   check-in; a new-tab click is left alone. */
el('profileLink').addEventListener('click',e=>{
  cancelOtherSave();
  checkin.profile=true;
  if(e.button!==0||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey){track('energy_tank_profile_click');saveCheckin();return;}
  e.preventDefault();
  const href=e.currentTarget.href;
  let waiting=2;const next=()=>{if(--waiting===0)location.href=href;};
  trackThenGo('energy_tank_profile_click',{},next);
  Promise.race([saveCheckin(true),new Promise(r=>setTimeout(r,1500))]).then(next);
});
el('feedbackOther').addEventListener('input',saveOtherSoon);
document.addEventListener('visibilitychange',()=>{if(document.hidden)flushOther(true);});
window.addEventListener('pagehide',()=>flushOther(true));
track('energy_tank_view',{},'view');
