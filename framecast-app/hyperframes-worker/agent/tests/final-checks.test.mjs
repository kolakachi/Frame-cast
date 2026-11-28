import test from 'node:test';import assert from 'node:assert/strict';
import {execFile} from 'node:child_process';import {promisify} from 'node:util';import {mkdtemp} from 'node:fs/promises';import {tmpdir} from 'node:os';
import {finalVerdict,unintendedBlanks,blankSpans,flashFrames,repairable,repairBrief,hasAudioTrack,silentAudio} from '../final-checks.mjs';
const run=promisify(execFile);
const plan={agreement:{required:['Maya lights the candle','Start with the $9 Test Pass']}};
const look={status:'checked',has_cast:true,required:[{item:'Maya lights the candle',status:'present',time:3.2},{item:'Start with the $9 Test Pass',status:'unclear',time:null,note:'spoken only'}],
 identity:{status:'consistent',times:[]},lettering:{status:'clean',times:[]},actions:[{shot:1,status:'present',time:3}]};

test('a clean video passes only when every blocking check could actually run', () => {
 const v=finalVerdict({plan,look,audio:{script_coverage:0.97,missing:[]},expectsSpeech:true,generatedPeople:true});
 assert.equal(v.status,'unverified','a spoken-only required item seen as unclear is not a pass');
 const seen=finalVerdict({plan:{agreement:{required:['Maya lights the candle']}},look,audio:{script_coverage:0.97,missing:[]},expectsSpeech:true,generatedPeople:true});
 assert.equal(seen.status,'passed');
});

test('lost words, a missing required item, identity drift, blank frames and a missing planned move block delivery', () => {
 const words=finalVerdict({plan:{},look:null,audio:{script_coverage:0.7,missing:['nine dollar test pass']},expectsSpeech:true});
 assert.equal(words.status,'blocked');assert.match(words.findings[0],/nine dollar test pass/);
 const missing=finalVerdict({plan,look:{...look,required:[{item:'Maya lights the candle',status:'missing',time:null}]},audio:{script_coverage:1,missing:[]},expectsSpeech:true,generatedPeople:true});
 assert.equal(missing.status,'blocked');
 const drift=finalVerdict({plan:{},look:{...look,identity:{status:'drift',times:[8.5],note:'different hair'}},generatedPeople:true});
 assert.equal(drift.status,'blocked');assert.match(drift.findings[0],/^At 8\.5 s: /);
 assert.equal(finalVerdict({plan:{},blanks:[{start:6,end:6.8}]}).status,'blocked');
 assert.equal(finalVerdict({plan:{},moves:[{code:'reference_move_missing',message:'never calls WM.iris'}]}).status,'blocked');
});

test('garbled lettering and an unclear directed action are advisory, never blocking', () => {
 const v=finalVerdict({plan:{},look:{...look,required:[],lettering:{status:'garbled',times:[4]},actions:[{shot:2,status:'missing',time:5}]},generatedPeople:true});
 assert.equal(v.status,'issues');assert.equal(v.checks.filter(c=>c.status==='fail').every(c=>!c.blocking),true);
});

test('a look that could not run leaves required items and identity unverified, not passed', () => {
 const v=finalVerdict({plan,look:{status:'unverified'},audio:{script_coverage:1,missing:[]},expectsSpeech:true,generatedPeople:true});
 assert.equal(v.status,'unverified');
 assert.deepEqual(v.checks.filter(c=>c.status==='unverified').map(c=>c.id).sort(),['identity','required']);
});

test('only blank stretches nobody asked for count: not a short fade out, nor a blink at frame 1; black opening the video does', async () => {
 assert.deepEqual(unintendedBlanks([{start:0,end:0.15},{start:6,end:7},{start:14.6,end:15}],15),[{start:6,end:7}]);
 assert.deepEqual(unintendedBlanks([{start:0,end:0.4}],15),[{start:0,end:0.4}],'the opening is the thumbnail');
 const dir=await mkdtemp(tmpdir()+'/blank-'),file=dir+'/v.mp4';
 await run('ffmpeg',['-loglevel','error','-y','-f','lavfi','-i','color=c=white:s=64x64:d=2','-f','lavfi','-i','color=c=black:s=64x64:d=1','-f','lavfi','-i','color=c=white:s=64x64:d=2','-filter_complex','[0][1][2]concat=n=3:v=1','-pix_fmt','yuv420p',file]);
 const spans=await blankSpans(file);
 assert.equal(spans.length,1);assert.ok(Math.abs(spans[0].start-2)<0.2&&Math.abs(spans[0].end-3)<0.2,JSON.stringify(spans));
});

test('only what the build can fix goes to a repair round; a changed person or a take\'s words go to the user', () => {
 const v=finalVerdict({plan:{agreement:{required:['The candle']}},look:{...look,required:[{item:'The candle',status:'missing'}],identity:{status:'drift',times:[9]}},blanks:[{start:6,end:7}],audio:{script_coverage:0.6,missing:['test pass']},expectsSpeech:true,generatedPeople:true});
 assert.deepEqual(repairable(v).map(c=>c.id).sort(),['blank','required','words']);
 assert.deepEqual(repairable(v,{takeUsed:true}).map(c=>c.id).sort(),['blank','required'],'a take speaks its own words: not a build fix');
 assert.match(repairBrief(repairable(v)),/at 6 s, No blank frames/);
});

test('each generated shot gets three frames inside its own window, numbered as the look check numbers shots',async()=>{
 const {shotWindows,shotFrames}=await import('../final-checks.mjs');
 const planMedia=[{kind:'voiceover',status:'succeeded',file:'vo.wav'},{kind:'generated_shot',status:'failed'},{kind:'generated_shot',status:'succeeded',file:'shot-b.mp4'}];
 const html='<video id="x" class="clip" src="shot-b.mp4" data-start="4" data-duration="5" muted></video>';
 const w=shotWindows(html,planMedia);
 assert.deepEqual(w,[{shot:2,start:4,end:9}]);
 assert.deepEqual(shotFrames(w,15),[{time:5,label:'shot 2'},{time:6.5,label:'shot 2'},{time:8.25,label:'shot 2'}]);
});

test('a teaching video whose ending does not answer its question gets an advisory finding',()=>{
 const v=finalVerdict({look:{status:'checked',answer:{status:'not_answered',note:'ends on a logo'}}});
 const c=v.checks.find(x=>x.id==='answer');
 assert.equal(c.status,'fail');assert.equal(c.blocking,false);assert.equal(v.status,'issues');
 assert.equal(finalVerdict({look:{status:'checked',answer:{status:'none'}}}).checks.some(x=>x.id==='answer'),false);
});

test('review P1: an unanswered requirement is never passed by an answer about another one',()=>{
 const plan={agreement:{required:['show the candle','show the price']}};
 const v=finalVerdict({plan,look:{status:'checked',required:[{id:'r2',item:'show the price',status:'present',time:4}]},blanks:[]});
 const by=Object.fromEntries(v.checks.filter(c=>c.id==='required').map(c=>[c.label,c.status]));
 assert.deepEqual(by,{'Must appear: show the candle':'unverified','Must appear: show the price':'pass'});
 assert.equal(v.status,'unverified');
 // An answer without ids, in another order, is matched by its words, not its position.
 const w=finalVerdict({plan,look:{status:'checked',required:[{item:'show the price',status:'present'}]},blanks:[]});
 assert.equal(w.checks.find(c=>c.label==='Must appear: show the candle').status,'unverified');
});

test('review P1: a blank-frame detector that could not run is unverified, not a pass',()=>{
 const v=finalVerdict({look:{status:'checked'},blanks:null});
 assert.equal(v.checks.find(c=>c.id==='blank').status,'unverified');assert.equal(v.status,'unverified');
});

test('review P1: a generated shot made from the user photo, with no cast sheet, is identity-checked',async()=>{
 const {peopleToKeep}=await import('../final-checks.mjs');
 const plan={media:[{kind:'generated_shot',refs:['avatar']}]},media=[{kind:'generated_shot',status:'succeeded'}];
 assert.equal(peopleToKeep(plan,media),true);
 assert.equal(peopleToKeep({media:[{kind:'generated_shot',refs:['Shop']}]},media),false);
 const v=finalVerdict({look:{status:'checked',has_cast:true,identity:{status:'drift',times:[3]}},blanks:[],generatedPeople:peopleToKeep(plan,media)});
 assert.equal(v.status,'blocked');
});

test('Unicode requirements stay distinct and ambiguous review answers cannot pass',()=>{
 const plan={agreement:{required:['显示蜡烛','显示价格']}};
 const review=required=>finalVerdict({plan,look:{status:'checked',required}});
 const v=review([{item:'显示价格',status:'present'}]);
 assert.deepEqual(v.checks.map(c=>c.status),['unverified','pass']);
 assert.equal(review([{id:'r1',status:'present'},{id:'r1',status:'missing'}]).checks[0].status,'unverified');
 assert.equal(review([{item:'显示价格',status:'present'},{item:'显示价格',status:'missing'}]).checks[1].status,'unverified');
 assert.equal(finalVerdict({plan:{agreement:{required:['!!!','???']}},look:{status:'checked',required:[{item:'???',status:'present'}]}}).status,'unverified');
});

test('unavailable runtime evidence remains unverified in the final verdict',async()=>{
 const {moveFindings}=await import('../move-check.mjs');
 const plan={scenes:[{transition_out:{move:'iris'}}]};
 for(const ran of [null,{error:'page inspection failed'}]){
  const moves=moveFindings({plan,sources:'function unused(){WM.iris(tl,el)}',ran,requireRuntime:true});
  const v=finalVerdict({plan,moves});
  assert.equal(v.status,'unverified');assert.equal(v.checks[0].status,'unverified');
 }
 assert.equal(finalVerdict({plan,moves:moveFindings({plan,sources:'WM.iris(tl,el)',ran:[],requireRuntime:true})}).status,'blocked');
 assert.equal(finalVerdict({plan,moves:moveFindings({plan,sources:'WM.iris(tl,el)',ran:[{move:'iris',calls:1}],requireRuntime:true})}).status,'passed');
});

test('words on screen too briefly to read block delivery and go back to the build',()=>{
 const v=finalVerdict({plan:{},look:{status:'checked'},reading:[{code:'reading_time',time:7.2,message:'"UGC" is fully on screen for 0.8 s; it needs 1.2 s to be read.'}]});
 assert.equal(v.status,'blocked');
 const fix=repairable(v);
 assert.deepEqual(fix.map(c=>c.id),['reading']);
 assert.match(repairBrief(fix),/at 7\.2 s, Every word on screen can be read .*0\.8 s/);
 assert.equal(finalVerdict({plan:{},look:{status:'checked'},reading:[]}).status,'passed');
});

test('a few scattered words the transcriber could not make out are a note, not lost narration', () => {
 // Production 2026-10-07: "Approve the plan" was spoken but not transcribed; 83% heard, no passage missing.
 const doubt=finalVerdict({plan:{},look:null,audio:{script_coverage:0.833,missing:[]},expectsSpeech:true});
 const w=doubt.checks.find(c=>c.id==='words');
 assert.equal(w.status,'unverified');assert.equal(w.blocking,false);assert.notEqual(doubt.status,'blocked');
 // Too little heard, or a whole passage missing, still blocks.
 assert.equal(finalVerdict({plan:{},look:null,audio:{script_coverage:0.6,missing:[]},expectsSpeech:true}).checks.find(c=>c.id==='words').status,'fail');
 assert.equal(finalVerdict({plan:{},look:null,audio:{script_coverage:0.85,missing:['approve the plan']},expectsSpeech:true}).status,'blocked');
});

test('a required voiceover or music is settled by listening, not by sight', () => {
 // Production 2026-10-07: "Voiceover and music" came back unverified ("Cannot verify audio content from visual frames").
 const plan={agreement:{required:['Voiceover and music','wyvstudio.com on the last frame']}};
 const look={status:'checked',required:[{id:'r1',status:'unclear',note:'Cannot verify audio content from visual frames alone'},{id:'r2',status:'present',time:14}]};
 const heard=finalVerdict({plan,look,audio:{script_coverage:1,missing:[],music:true},expectsSpeech:true});
 assert.equal(heard.checks.find(c=>c.label==='Must appear: Voiceover and music').status,'pass');
 assert.equal(heard.status,'passed');
 const silent=finalVerdict({plan,look,audio:{script_coverage:1,missing:[],music:false},expectsSpeech:true});
 assert.match(silent.checks.find(c=>c.label==='Must appear: Voiceover and music').message,/music/);
 assert.equal(silent.status,'blocked');
 assert.equal(finalVerdict({plan,look,audio:null,expectsSpeech:true}).checks.find(c=>c.label==='Must appear: Voiceover and music').status,'unverified');
 // CHECK-VOICE (Northside, 2026-10-07): one misheard number is the words check's finding, not a missing voice.
 const misheard=finalVerdict({plan,look,audio:{script_coverage:0.857,missing:['twenty five percent'],music:true,heard_words:26},expectsSpeech:true});
 assert.equal(misheard.checks.find(c=>c.label==='Must appear: Voiceover and music').status,'pass');
 assert.equal(misheard.checks.find(c=>c.id==='words').status,'fail','the missing words are still reported, once');
 const mute=finalVerdict({plan,look,audio:{script_coverage:0.1,missing:['the whole script'],music:true,heard_words:2},expectsSpeech:true});
 assert.match(mute.checks.find(c=>c.label==='Must appear: Voiceover and music').message,/voice is missing/);
});

test('a look that could not run says why (a vendor outage is not a quiet skip)', () => {
 const v=finalVerdict({plan:{agreement:{required:['The logo at the end']}},look:{status:'unverified',note:'the checking model is unavailable on our side'},audio:null,expectsSpeech:false});
 const c=v.checks.find(x=>x.id==='required');
 assert.equal(c.status,'unverified');assert.match(c.message,/checking model is unavailable on our side/);
 assert.equal(v.status,'unverified');
});
test('a name said wrongly blocks delivery, by ear; a pronunciation requirement is never settled by sight',()=>{
 const plan={agreement:{required:['WyvStudio said as "weave studio"']}};
 const look={status:'checked',required:[{id:'r1',status:'unclear',note:'audio cannot be verified from frames'}]};
 const wrong=finalVerdict({plan,look,audio:{script_coverage:1,missing:[],names:[{written:'WyvStudio',spoken:'weave studio',status:'fail',heard:'wyve studio',time:1.8}]}});
 assert.equal(wrong.status,'blocked');
 const said=wrong.checks.find(c=>c.id==='said');
 assert.deepEqual([said.status,said.blocking,said.message],['fail',true,'WyvStudio is said as "wyve studio" at 1.8 s, not "weave studio".']);
 assert.equal(wrong.checks.find(c=>c.id==='required').status,'fail');
 const right=finalVerdict({plan,look,audio:{script_coverage:1,missing:[],names:[{written:'WyvStudio',spoken:'weave studio',status:'pass',time:1.8}]}});
 assert.equal(right.checks.find(c=>c.id==='required').status,'pass');
 assert.equal(right.checks.find(c=>c.id==='said').status,'pass');
});
test('what the verdict hears carries the name results from the listening summary',async()=>{
 const {audioForVerdict}=await import('../final-checks.mjs');
 const names=[{written:'WyvStudio',spoken:'weave studio',status:'fail',heard:'wyve studio',time:1.8}];
 const a=audioForVerdict({script_coverage:1,missing:[],mix:{music:true},names});
 assert.deepEqual(a,{script_coverage:1,missing:[],music:true,names});
 assert.equal(finalVerdict({plan:{},look:{status:'checked'},audio:a}).checks.find(c=>c.id==='said').status,'fail');
 assert.equal(audioForVerdict(null),null);
});
test('"No voiceover" passes when nothing is said and fails when a voice is heard; a voice requirement still needs the voice',async()=>{
 const {finalVerdict}=await import('../final-checks.mjs');
 const plan={agreement:{required:['No voiceover; music and effects only','Has a voiceover']}};
 const look={status:'checked',required:[]};
 const req=(audio)=>finalVerdict({plan,look,audio}).checks.filter(c=>c.id==='required').map(c=>c.status);
 assert.deepEqual(req({heard_words:0,music:true,script_coverage:null,missing:[]}),['pass','fail'],'silent voice track with music: no-voiceover passes, a required voiceover fails');
 assert.deepEqual(req({heard_words:40,music:true,script_coverage:0.95,missing:[]}),['fail','pass'],'a voice heard: no-voiceover fails, a required voiceover passes');
 const message=finalVerdict({plan:{agreement:{required:['No voiceover; music and effects only']}},look,audio:{heard_words:40,music:true}}).checks.find(c=>c.id==='required').message;
 assert.match(message,/a voice was heard/);
});

test('a single wrong frame is found and blocks (the build fixes it); a hard cut and a fade are not glitches', async () => {
 const dir=await mkdtemp(tmpdir()+'/flash-');
 const make=async(name,vf)=>{const f=dir+'/'+name+'.mp4';await run('ffmpeg',['-loglevel','error','-y','-f','lavfi','-i','color=c=0x3366aa:s=96x96:d=2:r=24','-vf',vf,'-pix_fmt','yuv420p',f]);return f;};
 // Frame 24 (1 s) is white for one frame.
 const flash=await flashFrames(await make('flash',"drawbox=x=0:y=0:w=96:h=96:color=white:t=fill:enable='eq(n,24)'"),2);
 assert.equal(flash.length,1,JSON.stringify(flash));assert.ok(Math.abs(flash[0].time-1)<0.1);
 // A hard cut at 1 s to another colour, and a slow fade, are not glitches.
 assert.deepEqual(await flashFrames(await make('cut',"drawbox=x=0:y=0:w=96:h=96:color=orange:t=fill:enable='gte(n,24)'"),2),[]);
 assert.deepEqual(await flashFrames(await make('fade','fade=t=out:st=0.5:d=1'),2),[]);
 const v=finalVerdict({blanks:[],flashes:flash});
 assert.equal(v.status,'blocked');assert.deepEqual(repairable(v).map(c=>c.id),['flash']);
});

test('a rule about how the video is made is settled by what was bought, not by sight', () => {
 const plan={agreement:{required:['No AI video clips','Ridge 2 shoe shown on screen']}};
 const look={status:'checked',required:[{id:'r1',status:'unclear',note:'cannot tell from frames'},{id:'r2',status:'present',time:0.5}]};
 const ok=finalVerdict({plan,look,media:[{kind:'ai_image',status:'succeeded'},{kind:'voiceover',status:'succeeded'}]});
 assert.equal(ok.checks.find(c=>c.label==='Must appear: No AI video clips').status,'pass');
 const bad=finalVerdict({plan,look,media:[{kind:'generated_shot',status:'succeeded'}]});
 const c=bad.checks.find(c=>c.label==='Must appear: No AI video clips');
 assert.equal(c.status,'fail');assert.match(c.message,/generated shot/);
 assert.equal(finalVerdict({plan:{agreement:{required:['No stock footage']}},look,media:[{kind:'stock_video',status:'succeeded'}]}).checks.find(c=>/stock/.test(c.label)).status,'fail');
});

test('what the voice says is settled by ear, not by sight (REQ-SPOKEN)', () => {
 const narration=['Branded video without a shoot.','Start at WyvStudio.'];
 const plan={narration,on_screen_copy:['Shop now'],agreement:{required:["Closing line says 'Start at WyvStudio'",'URL never spoken, stays on screen only',"Button says 'Shop now'"]}};
 const look={status:'checked',required:[{id:'r1',status:'missing',note:'no such text on screen'},{id:'r2',status:'present'},{id:'r3',status:'present',time:12}]};
 const heard={script_coverage:1,missing:[],music:false,heard_words:9,heard_text:'branded video without a shoot start at weave studio'};
 const v=finalVerdict({plan,look,audio:heard,expectsSpeech:true});
 const of=l=>v.checks.find(c=>c.label==='Must appear: '+l);
 assert.equal(of("Closing line says 'Start at WyvStudio'").status,'pass','in the script and not missing: said (the transcript writes how it sounded)');
 assert.equal(of('URL never spoken, stays on screen only').status,'pass');
 assert.equal(of("Button says 'Shop now'").status,'pass','on-screen text stays with the look');
 const lost=finalVerdict({plan,look,audio:{...heard,script_coverage:0.6,missing:['start at wyvstudio']},expectsSpeech:true});
 assert.equal(lost.checks.find(c=>c.label==="Must appear: Closing line says 'Start at WyvStudio'").status,'fail');
 const url=finalVerdict({plan:{...plan,agreement:{required:['Voice never speaks wyvstudio.com aloud']}},look:{status:'checked',required:[{id:'r1',status:'unclear'}]},audio:{...heard,heard_text:'go to wyvstudio dot com'},expectsSpeech:true});
 assert.equal(url.checks.find(c=>c.id==='required').status,'fail');
 assert.match(url.checks.find(c=>c.id==='required').message,/said aloud/);
});

test('light and dark switches are measured, not judged from single frames (CHECK-SWITCH)', async () => {
 const {switchesIn}=await import('../final-checks.mjs');
 const series=[230,231,229,40,41,42,228,230,229,45,44];
 assert.deepEqual(switchesIn(series,10).map(s=>[s.time,s.to]),[[0.3,'dark'],[0.6,'light'],[0.9,'dark']]);
 assert.deepEqual(switchesIn([200,190,170,150,130,110],10),[],'a slow fade is not a switch');
 const plan={agreement:{required:['Paper and charcoal hard switches on hits','Ends on the wordmark']}};
 const look={status:'checked',required:[{id:'r1',status:'missing',note:'one frame shows paper only'},{id:'r2',status:'present',time:14}]};
 const v=finalVerdict({plan,look,switches:[{time:1.6},{time:4.2},{time:6.3}]});
 assert.equal(v.checks.find(c=>c.label==='Must appear: Paper and charcoal hard switches on hits').status,'pass');
 assert.equal(v.status,'passed');
 assert.equal(finalVerdict({plan,look,switches:[]}).checks.find(c=>c.label.startsWith('Must appear: Paper')).status,'fail');
 assert.equal(finalVerdict({plan,look,switches:null}).checks.find(c=>c.label.startsWith('Must appear: Paper')).status,'fail','not measured: the look decides as before');
});

test('a file with no audio track is heard as silence (L4)', async () => {
 const dir=await mkdtemp(tmpdir()+'/fc-silent-');
 const mute=dir+'/mute.mp4',voiced=dir+'/voiced.mp4';
 await run('ffmpeg',['-loglevel','error','-y','-f','lavfi','-i','color=c=white:s=64x64:d=1','-pix_fmt','yuv420p',mute]);
 await run('ffmpeg',['-loglevel','error','-y','-f','lavfi','-i','color=c=white:s=64x64:d=1','-f','lavfi','-i','sine=d=1','-shortest','-pix_fmt','yuv420p',voiced]);
 assert.equal(await hasAudioTrack(mute),false);
 assert.equal(await hasAudioTrack(voiced),true);
 assert.equal(await hasAudioTrack(dir+'/missing.mp4'),null,'an unreadable file is not called silent');
 // "No voiceover or music" on a silent video passes instead of going to a repair round.
 const quiet={agreement:{required:['No voiceover or music']}};
 const ok=finalVerdict({plan:quiet,look:{status:'checked',has_cast:false,required:[]},audio:silentAudio(quiet),expectsSpeech:false});
 assert.equal(ok.checks.find(c=>c.label==='Must appear: No voiceover or music').status,'pass');
 // A video that should speak and has no track fails, never unverified.
 const spoken={narration:['Light it at six']};
 const bad=finalVerdict({plan:spoken,look:null,audio:silentAudio(spoken),expectsSpeech:true});
 assert.equal(bad.checks.find(c=>c.id==='words').status,'fail');
});
test('under half the script heard is a severe failure; most of it heard is an ordinary one',async()=>{
 const {finalVerdict}=await import('../final-checks.mjs');
 const silent=finalVerdict({plan:{},look:null,audio:{script_coverage:0,missing:['haruskah kamu bertahan']},expectsSpeech:true}).checks.find(c=>c.id==='words');
 assert.equal(silent.status,'fail');assert.equal(silent.severe,true);assert.equal(silent.heard,0);
 const most=finalVerdict({plan:{},look:null,audio:{script_coverage:0.7,missing:['nine dollar test pass']},expectsSpeech:true}).checks.find(c=>c.id==='words');
 assert.equal(most.status,'fail');assert.equal(most.severe,undefined);
});
