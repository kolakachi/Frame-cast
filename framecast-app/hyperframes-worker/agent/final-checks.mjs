// The checks on the finished video (todo D), run on the final encode after render, not on the source clips: an
// action trimmed out in the edit is a miss. Each check is pass, fail or unverified, with times as evidence. Blocking
// checks are the approved content and technical faults: lost words, a missing required item, a person who changes
// between shots, unintended blank frames, a planned move left out. Polish (lettering in the picture, a directed action
// that is unclear) is advisory. A check that could not run is "unverified" and never counts as a pass.
import {execFile} from 'node:child_process';import {promisify} from 'node:util';import {readFile,mkdtemp,rm} from 'node:fs/promises';import {tmpdir} from 'node:os';
const run=promisify(execFile);

/** Stretches of (near) black picture: [{start, end}]. */
export async function blankSpans(file,ffmpeg='ffmpeg'){
 const {stderr}=await run(ffmpeg,['-hide_banner','-nostats','-i',file,'-an','-vf','blackdetect=d=0.2:pic_th=0.97:pix_th=0.08','-f','null','-'],{timeout:120000,maxBuffer:16*1024*1024});
 return [...stderr.matchAll(/black_start:([\d.]+)\s+black_end:([\d.]+)/g)].map(m=>({start:+Number(m[1]).toFixed(2),end:+Number(m[2]).toFixed(2)}));
}

/**
 * Single wrong frames: a frame that differs from both neighbours while the frames either side of it match (a
 * double-printed label, an element that blinks out for one frame, a stray flash). A hard cut never matches, because
 * the frames either side of it differ. Measured on 96 px greyscale; returns [{time, diff}], one per glitch.
 * (The method is from howseen-ai/claude-motion-design, MIT.)
 */
export async function flashFrames(file,duration,ffmpeg='ffmpeg'){
 const S=96,N=S*S;
 const {stdout}=await run(ffmpeg,['-hide_banner','-loglevel','error','-i',file,'-an','-vf',`scale=${S}:${S},format=gray`,'-f','rawvideo','-'],{timeout:180000,maxBuffer:512*1024*1024,encoding:'buffer'});
 const count=Math.floor(stdout.length/N);if(count<3)return [];
 const fps=duration>0?count/duration:24;
 const diff=(i,j)=>{let s=0;for(let k=0,a=i*N,b=j*N;k<N;k++)s+=Math.abs(stdout[a+k]-stdout[b+k]);return s/N;};
 const step=Array.from({length:count-1},(_,i)=>diff(i,i+1));
 const out=[];
 for(let n=1;n<count-1;n++){
  const m=Math.min(step[n-1],step[n]);
  if(m>2&&diff(n-1,n+1)<0.35*m&&!(out.length&&n-out.at(-1).frame<=1))out.push({frame:n,time:+(n/fps).toFixed(2),diff:+m.toFixed(1)});
 }
 return out.map(({time,diff})=>({time,diff}));
}

/**
 * Hard light/dark switches: frame to frame, the whole picture's brightness jumps (cream to charcoal and back). A rule
 * about change over time can't be judged from single frames (CHECK-SWITCH: "paper and charcoal hard switches on hits"
 * failed as not seen on a video that switches on every beat), so the change is measured. Returns [{time, from, to}].
 */
export async function brightnessSwitches(file,duration,ffmpeg='ffmpeg'){
 const S=32,N=S*S;
 const {stdout}=await run(ffmpeg,['-hide_banner','-loglevel','error','-i',file,'-an','-vf',`scale=${S}:${S},format=gray`,'-f','rawvideo','-'],{timeout:180000,maxBuffer:128*1024*1024,encoding:'buffer'});
 const count=Math.floor(stdout.length/N);if(count<2)return [];
 const fps=duration>0?count/duration:24;
 const mean=Array.from({length:count},(_,i)=>{let s=0;for(let k=i*N;k<(i+1)*N;k++)s+=stdout[k];return s/N;});
 return switchesIn(mean,fps);
}

/** The switches in a brightness series: a jump of at least 60 (of 255) between neighbouring frames, light to dark or back. */
export function switchesIn(mean,fps){
 const out=[];
 for(let n=1;n<mean.length;n++){const a=mean[n-1],b=mean[n];
  if(Math.abs(b-a)>=60&&!(out.length&&n-out.at(-1).frame<=2))out.push({frame:n,time:+(n/fps).toFixed(2),from:a>b?'light':'dark',to:a>b?'dark':'light'});}
 return out.map(({time,from,to})=>({time,from,to}));
}

/** A rule about the picture switching between light and dark ("paper and charcoal hard switches", "flips to black"). */
export const LIGHT_DARK_SWITCH=/\b(switch\w*|flip\w*|alternat\w*|swap\w*|toggl\w*|invert\w*|hard cuts?)\b/i;
export const LIGHT_DARK_WORDS=/\b(light|dark|paper|charcoal|cream|black|white|bright|ink|background|field|colou?rs?|invert\w*|day|night)\b/i;

/** Blank picture nobody asked for: anything but a fade out at the very end (the opening is the thumbnail: no black). */
export function unintendedBlanks(spans,duration){
 return spans.filter(s=>!(s.start<=0.05&&s.end<=0.2)&&!(duration&&s.end>=duration-0.05&&s.end-s.start<=0.6));
}

export const MAX_LOOK_FRAMES=40;

/** Frames spread over the video for the look check, plus extra [{time, label}] (a shot's own frames): [{time, path, label?}]. */
export async function sampleFrames(file,duration,{count=16,extra=[],ffmpeg='ffmpeg'}={}){
 const dir=await mkdtemp(tmpdir()+'/final-frames-'),n=Math.max(4,Math.min(count,Math.round(duration*1.2)));
 // At most MAX_LOOK_FRAMES in all: the app takes 40 frames in one look (fair credits 1.5, 2026-10-20: over 20 the
 // server refused the upload and the picture checks never ran).
 const times=[...Array.from({length:n},(_,k)=>({time:+((duration*(k+0.5))/n).toFixed(2)})),...extra].slice(0,MAX_LOOK_FRAMES);
 const out=[];
 for(const [k,f] of times.entries()){const p=dir+'/f'+k+'.jpg';try{await run(ffmpeg,['-hide_banner','-loglevel','error','-y','-ss',String(f.time),'-i',file,'-frames:v','1','-vf','scale=384:-2','-q:v','6',p],{timeout:30000});out.push({...f,path:p});}catch{/* a frame that cannot be read is left out */}}
 return {frames:out,cleanup:()=>rm(dir,{recursive:true,force:true})};
}

/**
 * Where each generated shot plays in the composition (D2): [{shot, start, end}], shot numbered in plan-media order
 * among generated shots (as the look check numbers them). html: the composition's index.html.
 */
export function shotWindows(html,planMedia=[]){
 const out=[];
 planMedia.filter(m=>m.kind==='generated_shot').forEach((m,k)=>{
  if(m.status!=='succeeded'||!m.file)return;
  for(const t of String(html||'').matchAll(/<video\b[^>]*>/gi)){
   const a=Object.fromEntries([...t[0].matchAll(/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("([^"]*)"|'([^']*)')/g)].map(x=>[x[1].toLowerCase(),x[3]??x[4]]));
   const start=Number(a['data-start']),dur=Number(a['data-duration']);
   if(a.src===m.file&&Number.isFinite(start)&&dur>0){out.push({shot:k+1,start,end:start+dur});break;}
  }
 });
 return out;
}

/** Three frames inside each shot's window (early, middle, late), for its directed action: [{time, label}]. */
export function shotFrames(windows,duration,max=6){
 return windows.slice(0,max).flatMap(w=>[0.2,0.5,0.85].map(p=>({time:+Math.min(duration-0.05,w.start+(w.end-w.start)*p).toFixed(2),label:'shot '+w.shot})));
}

const at=t=>Number.isFinite(t)?'At '+Number(t).toFixed(1)+' s: ':'';

/** What the final verdict hears from the listening check's summary (names included: GTM-1 found them dropped here). */
export function audioForVerdict(summary){
 if(!summary)return null;
 return {script_coverage:summary.script_coverage,missing:summary.missing,music:summary.mix?.music===true,names:summary.names||[],...(Number.isFinite(summary.heard_words)?{heard_words:summary.heard_words}:{}),
  ...(typeof summary.heard_text==='string'?{heard_text:summary.heard_text}:{})};
}

/**
 * A rule about what is said, settled by ear, not by sight (REQ-SPOKEN: "Closing line says 'Start at WyvStudio'" was blocked
 * as not seen on a voice-only version that says it, 2026-10-14). A quoted phrase the voice should say passes when it is
 * heard, or when it is in the script and no missing passage covers it; "the URL is never spoken" fails only when the
 * address is heard. Null when the rule is not about speech.
 */
export function spokenRule(item,{audio,narration=[],onScreen=[],key}){
 const never=/\b(never|not|no|without)\b[^.;]{0,30}\b(spoken|speaks?|said|says?|aloud|read out)\b|\b(spoken|said|read out)\b[^.;]{0,12}\b(never|not)\b/i;
 if(never.test(item)&&/\b(url|web ?address|website|domain|link)\b|\b[a-z0-9-]+\.(com|co|io|ai|app|net|org|shop)\b/i.test(item)){
  if(!audio||typeof audio.heard_text!=='string')return {status:'unverified',message:'The final audio could not be listened to.'};
  const domain=/\b([a-z0-9-]+)\.(com|co|io|ai|app|net|org|shop)\b/i.exec(item);
  const heard=` ${audio.heard_text} `;
  const spokenUrl=/ (dot|www|slash) /.test(heard)&&(!domain||heard.includes(' '+key(domain[1])+' '));
  return spokenUrl?{status:'fail',message:'The web address is said aloud.'}:{status:'pass',message:''};
 }
 const quoted=[...String(item).matchAll(/["“”‘’']([^"“”‘’']{3,80})["“”‘’']/g)].map(m=>m[1]).filter(q=>key(q));
 if(!quoted.length)return null;
 const script=' '+key(narration.join(' '))+' ',screen=' '+key(onScreen.join(' '))+' ';
 // About the voice outright, or "says" with a line that is in the script and not on screen ("Button says 'Shop now'" is on screen).
 const voiceWords=/\b(voice ?-?over|voice|narrat\w*|spoken|speaks?|aloud|closing line|final line|last line|line says|narrator)\b/i.test(item);
 const saysScript=/\b(says?|said|saying)\b/i.test(item)&&quoted.every(q=>script.includes(' '+key(q)+' ')&&!screen.includes(' '+key(q)+' '));
 if(!voiceWords&&!saysScript)return null;
 if(!audio)return {status:'unverified',message:'The final audio could not be listened to.'};
 const heard=typeof audio.heard_text==='string'?' '+audio.heard_text+' ':null;
 const results=quoted.map(q=>{const k=key(q);
  if(heard&&heard.includes(' '+k+' '))return 'pass';
  const inScript=script.includes(' '+k+' ');
  const lost=(audio.missing||[]).some(m=>{const mk=key(m);return mk&&(k.includes(mk)||mk.includes(k));});
  if(inScript&&lost)return 'fail';
  if(inScript&&(audio.script_coverage??0)>=0.5)return 'pass';
  return 'unverified';});
 const bad=quoted[results.indexOf('fail')],unsure=quoted[results.indexOf('unverified')];
 return results.includes('fail')?{status:'fail',message:'Not heard in the final audio: "'+bad+'".'}
  :results.includes('unverified')?{status:'unverified',message:'"'+unsure+'" could not be confirmed by ear. Give it a listen.'}:{status:'pass',message:''};
}

/**
 * Combines the measurements into checks. look: the vision verdict ({status:'checked'|'unverified', required, identity,
 * lettering, actions}); audio: the listening summary; moves: missing planned moves; blanks: unintended blank spans.
 */
export function finalVerdict({plan={},look=null,audio=null,moves=[],reading=[],blanks=[],flashes=[],switches=null,expectsSpeech=false,generatedPeople=false,media=null}){
 const checks=[];
 const add=(id,label,status,blocking,message,times=[])=>checks.push({id,label,status,blocking,message,times});
 // Approved words (narration or a take) in the delivered audio.
 if(expectsSpeech){
  if(!audio)add('words','Every approved word is spoken','unverified',true,'The final audio could not be listened to.');
  else{const coverage=audio.script_coverage??0,missing=audio.missing||[];
   // Every passage heard but a few scattered words not made out: the transcriber's doubt, not lost narration.
   if(!missing.length&&coverage<0.9&&coverage>=0.75)add('words','Every approved word is spoken','unverified',false,`Every passage was heard; a few single words (${Math.round((1-coverage)*100)}%) could not be made out. Give it a listen.`);
   else{const ok=coverage>=0.9&&!missing.length;
    add('words','Every approved word is spoken',ok?'pass':'fail',true,ok?'':'Missing from the narration: "'+(missing[0]??'some words')+'".');
    // Under half the script heard is no voice, not a missed word: the version is not ready, and says so first
    // (2026-11-21, ws 115: a silent take was delivered under a note about caption timing).
    if(!ok&&coverage<0.5)Object.assign(checks[checks.length-1],{severe:true,heard:Math.round(coverage*100)});}}
 }
 // Names with a saved pronunciation, by ear (GTM-1 #5 said "Wyve Studio" for "weave studio").
 const names=audio?.names||[];
 const wrong=names.filter(n=>n.status==='fail');
 if(wrong.length)add('said','Names are said as saved','fail',true,wrong.map(n=>`${n.written} is said as "${n.heard}"${Number.isFinite(n.time)?' at '+n.time+' s':''}, not "${n.spoken}"`).join('; ')+'.',wrong.map(n=>n.time).filter(Number.isFinite));
 else if(names.length&&names.some(n=>n.status!=='pass'))add('said','Names are said as saved','unverified',false,names.filter(n=>n.status!=='pass').map(n=>`${n.written} could not be confirmed as "${n.spoken}"`).join('; ')+'. Give it a listen.');
 else if(names.length)add('said','Names are said as saved','pass',true,'');
 // The agreement's required items, by sight (spoken items are settled by listening).
 const required=plan.agreement?.required||[];
 if(required.length){
  if(look?.status!=='checked')add('required','Everything that must appear is in the video','unverified',true,'The final video could not be looked at'+(look?.note?': '+String(look.note).slice(0,120):'')+'.');
  else for(const [k,item] of required.entries()){
   // The plan's own items decide, matched by their id (r1, r2…) or exact wording, never by position: an item the
   // look did not answer stays unverified, and an answer about another item never passes it.
   const key=x=>typeof x==='string'?x.normalize('NFC').toLowerCase().replace(/[^\p{L}\p{N}]+/gu,' ').trim():'';
   const answers=Array.isArray(look.required)?look.required.filter(x=>x&&typeof x==='object'):[];
   const byId=answers.filter(x=>x.id==='r'+(k+1));
   const exact=answers.filter(x=>!x.id&&key(item)&&key(x.item)===key(item));
   const matches=byId.length?byId:required.filter(x=>key(x)===key(item)).length===1?exact:[];
   const r=matches.length===1?matches[0]:{status:'unclear'};
   // How a name is said is settled by the saved pronunciation check above, never by sight.
   const said=/said as|pronounc/i.test(item)?names.find(n=>key(item).includes(key(n.written))):null;
   if(said){add('required','Must appear: '+item,said.status==='pass'?'pass':said.status==='fail'?'fail':'unverified',true,said.status==='pass'?'':said.status==='fail'?`Heard "${said.heard}", not "${said.spoken}".`:'Could not be confirmed by ear. Give it a listen.',Number.isFinite(said.time)?[said.time]:[]);continue;}
   // What the voice says is settled by ear (REQ-SPOKEN): a quoted line it should say, or a web address it must not.
   const spokenCheck=r.status!=='present'||/\b(never|not)\b/i.test(item)?spokenRule(item,{audio,narration:plan.narration||[],onScreen:plan.on_screen_copy||plan.callouts||[],key}):null;
   if(spokenCheck){add('required','Must appear: '+item,spokenCheck.status,true,spokenCheck.message);continue;}
   // Sound (a voiceover, music) is settled by listening, not by sight: the look cannot hear it.
   const voice=/\b(voice ?-?over|voice|narrat\w*|spoken|narrator)\b/i.test(item),music=/\b(music|soundtrack|score|jingle)\b/i.test(item);
   // "No voiceover" asks for silence from the voice, not for a voice (the Laban build was blocked, and two repair rounds
   // spent, on "No voiceover; music and effects only", 2026-10-08).
   // "No voiceover or music" rules out both, as does "without music and voice".
   const noVoice=/\b(no|without|zero)\s+(?:[\w-]+\s+(?:or|and|nor)\s+(?:no\s+)?)?(voice ?-?over|voice|narrat\w*|narrator|speech|spoken)/i.test(item),noMusic=/\b(no|without)\s+(?:[\w-]+\s+(?:or|and|nor)\s+(?:no\s+)?)?(music|soundtrack|score)/i.test(item);
   if((voice||music)&&r.status!=='present'&&r.status!=='missing'){
    // A voice is there when much of the script is heard; whether every word is said is the words check's job (CHECK-VOICE:
    // Northside's "voiceover and music throughout" failed as "the voice is missing" over one misheard number, 2026-10-07).
    const heardVoice=noVoice?(audio?.heard_words??Infinity)<=3:!voice||(audio&&(audio.script_coverage!=null?audio.script_coverage>=0.5:(audio.heard_words??0)>=4));
    const heardMusic=noMusic?audio?.music===false:!music||audio?.music===true;
    const wrong=[!heardVoice&&(noVoice?'a voice was heard':'the voice is missing'),!heardMusic&&(noMusic?'music was heard':'the music is missing')].filter(Boolean);
    if(!audio)add('required','Must appear: '+item,'unverified',true,'The final audio could not be listened to.');
    else add('required','Must appear: '+item,wrong.length?'fail':'pass',true,wrong.length?'In the final audio, '+wrong.join(' and ')+'.':'');
    continue;
   }
   // A rule about how it is made ("No AI video clips", "no stock footage") is not something a frame shows: it is settled
   // by what the build bought (the neo-brutalism proof, 2026-10-16, was blocked as "could not be confirmed by sight").
   const rule=/\b(no|without|zero|avoid)\b[^.;]*?\b(clips?|footage|videos?|stock|images?|pictures?|photos?|stills?)\b/i.exec(item);
   if(rule&&Array.isArray(media)){
    const kinds=/stock/i.test(rule[0])?['stock_video','stock_image']:/\b(images?|pictures?|photos?|stills?)\b/i.test(rule[0])?['ai_image']:['generated_shot','animate_image','ugc_take','talking_shot','talking_take'];
    const used=media.filter(m=>kinds.includes(m.kind)&&m.status==='succeeded');
    add('required','Must appear: '+item,used.length?'fail':'pass',true,used.length?'The build used '+used.length+' '+(used.length>1?'items':'item')+' this rules out ('+[...new Set(used.map(m=>m.kind.replace(/_/g,' ')))].join(', ')+').':'');
    continue;
   }
   // Light/dark switches are measured on the video, not judged from single frames (CHECK-SWITCH).
   if(r.status!=='present'&&Array.isArray(switches)&&LIGHT_DARK_SWITCH.test(item)&&LIGHT_DARK_WORDS.test(item)){
    const many=switches.length>=2;
    add('required','Must appear: '+item,many?'pass':'fail',true,many?'':switches.length?'The picture switches between light and dark only once.':'The picture never switches between light and dark.',switches.slice(0,6).map(x=>x.time));
    continue;
   }
   if(r.status==='missing')add('required','Must appear: '+item,'fail',true,'Not seen in the final video'+(r.note?' ('+r.note+')':'')+'.');
   else add('required','Must appear: '+item,r.status==='present'?'pass':'unverified',true,r.status==='present'?'':'Could not be confirmed by sight'+(r.note?': '+r.note:'')+'.',r.time!=null?[r.time]:[]);
  }
 }
 // The same people throughout (when generated people and their cast exist).
 if(generatedPeople){
  if(look?.status!=='checked'||!look.has_cast)add('identity','The same people throughout','unverified',true,'Identity could not be compared with the approved cast.');
  else if(look.identity?.status==='drift')add('identity','The same people throughout','fail',true,'A person looks different from the approved cast'+(look.identity.note?': '+look.identity.note:'')+'.',look.identity.times||[]);
  else add('identity','The same people throughout',look.identity?.status==='consistent'?'pass':'unverified',true,'');
 }
 // Lettering baked into generated pictures: advisory (real packaging and overlays are fine).
 if(look?.status==='checked'&&look.lettering?.status==='garbled')add('lettering','No garbled lettering in the picture','fail',false,'Garbled letters or a fake logo'+(look.lettering.note?': '+look.lettering.note:'')+'.',look.lettering.times||[]);
 // Directed actions of generated shots: advisory unless the agreement requires them (handled above).
 for(const a of look?.status==='checked'?look.actions||[]:[])if(a.status==='missing')add('action-'+a.shot,'Shot '+a.shot+' shows its action','fail',false,'Its directed action is not visible'+(a.note?': '+a.note:'')+'.',a.time!=null?[a.time]:[]);
 // A teaching video's last image answers its opening question: advisory.
 if(look?.status==='checked'&&look.answer?.status==='not_answered')add('answer','The ending answers the opening question','fail',false,'The last frames do not answer it'+(look.answer.note?': '+look.answer.note:'')+'.');
 // Unintended blank frames: a technical fault; a detector that could not run is unverified, never a pass.
 if(blanks===null)add('blank','No blank frames','unverified',true,'Blank frames could not be measured.');
 else if(blanks.length)add('blank','No blank frames','fail',true,'The picture goes blank'+(blanks.length>1?' '+blanks.length+' times':'')+'.',blanks.map(b=>b.start));
 // A single wrong frame (a blink, a double print, a stray flash): a technical fault the build can fix.
 if(flashes?.length)add('flash','No single-frame glitches','fail',true,'One frame differs from the frames either side'+(flashes.length>1?' ('+flashes.length+' times)':'')+': something blinks, doubles or flashes for a single frame.',flashes.map(f=>f.time));
 // Planned moves the plan named (a reference move, the signature move): blocking.
 for(const m of moves)add('move','Planned move: '+(m.move?String(m.move).replace(/_/g,' '):'move'),m.status==='unverified'?'unverified':'fail',true,String(m.message||'A planned move is missing.'),m.time!=null?[m.time]:[]);
 // Words on screen too briefly to read (the delivery check's reading time): blocking, and the build can fix it.
 if(reading?.length)add('reading','Every word on screen can be read','fail',true,reading.map(r=>String(r.message||'')).filter(Boolean).slice(0,3).join(' ')||'Some words are not on screen long enough to read.',reading.map(r=>r.time).filter(t=>t!=null));
 const blocked=checks.some(c=>c.blocking&&c.status==='fail'),unverified=checks.some(c=>c.blocking&&c.status==='unverified');
 return {status:blocked?'blocked':unverified?'unverified':checks.some(c=>c.status==='fail')?'issues':'passed',checks:checks.slice(0,24),
  findings:checks.filter(c=>c.status==='fail').map(c=>at(c.times?.[0])+c.label+(c.message?': '+c.message:'')).slice(0,8)};
}

/** People whose identity must hold: a take, a cast sheet, or a generated shot made from the user's own photo. */
export function peopleToKeep(plan={},planMedia=[]){
 const fromPhoto=(plan.media||[]).some(m=>m?.kind==='generated_shot'&&((m.refs||[]).includes('avatar')||m.first_frame==='avatar'||m.presenter==='avatar'));
 return planMedia.some(m=>m.kind==='ugc_take'&&m.status==='succeeded')||planMedia.some(m=>m.kind==='reference_sheet')||fromPhoto;
}

/** Whether the file has an audio stream at all; null when that could not be read. */
export async function hasAudioTrack(file,ffmpeg='ffmpeg'){
 try{const {stderr}=await run(ffmpeg,['-hide_banner','-i',file],{timeout:30000}).catch(e=>({stderr:String(e?.stderr??'')}));
  if(!/Stream #/.test(stderr))return null;
  return /Stream #[^\n]*Audio:/.test(stderr);}catch{return null;}
}

/**
 * What a file with no audio track sounds like: silence, as heard. A silent video's "no voice or music" check could not
 * run and was sent to a repair round (fair credits L4, 2026-10-20); a video that should speak and has no track fails.
 */
export function silentAudio(plan={}){
 const narration=(plan.narration||[]).filter(t=>String(t).trim());
 return {script_coverage:narration.length?0:null,missing:narration,music:false,names:[],heard_words:0,heard_text:'',no_track:true};
}

/** Runs the measurements on the final file and returns the verdict. look(frames) sends frames to the app's vision check. */
export async function finalChecks({file,duration,plan={},planMedia=[],audioSummary=null,moves=[],reading=[],look,html='',ffmpeg='ffmpeg'}){
 if(!audioSummary&&await hasAudioTrack(file,ffmpeg)===false)audioSummary=silentAudio(plan);
 let blanks=null;try{blanks=unintendedBlanks(await blankSpans(file,ffmpeg),duration);}catch{/* reported as unverified */}
 let flashes=[];try{flashes=await flashFrames(file,duration,ffmpeg);}catch{/* advisory measurement: a failure adds nothing */}
 // Measured only when a required item is about light/dark switching; a measurement that fails leaves it to the look.
 let switches=null;if((plan.agreement?.required||[]).some(i=>LIGHT_DARK_SWITCH.test(i)&&LIGHT_DARK_WORDS.test(i)))try{switches=await brightnessSwitches(file,duration,ffmpeg);}catch{}
 const generated=planMedia.some(m=>['generated_shot','ugc_take'].includes(m.kind)&&m.status==='succeeded');
 const generatedPeople=generated&&peopleToKeep(plan,planMedia);
 const needsLook=generated||(plan.agreement?.required||[]).length>0;
 let verdict=null;
 if(needsLook&&look){
  const {frames,cleanup}=await sampleFrames(file,duration,{ffmpeg,extra:shotFrames(shotWindows(html,planMedia),duration)});
  // A look that errors says why (GTM-1 #6 showed only "could not be looked at" and the reason was lost).
  try{verdict=await look(await Promise.all(frames.map(async f=>({time:f.time,label:f.label,jpeg:await readFile(f.path)}))));}catch(e){verdict={status:'unverified',note:'the check request failed: '+String(e?.message||e).slice(0,100)};}finally{await cleanup();}
 }
 const expectsSpeech=plan.settings_audio!=='silent'&&((plan.narration||[]).length>0||planMedia.some(m=>m.kind==='ugc_take'&&m.status==='succeeded'));
 return finalVerdict({plan,look:verdict??{status:'unverified'},audio:audioSummary,moves,reading,blanks,flashes,switches,expectsSpeech,generatedPeople,media:planMedia});
}

/**
 * What the build can fix itself after a blocked final check: a required item not in view, blank frames, a single-frame glitch, a planned
 * move left out, words on screen too briefly to read, narration cut short when it is our own narration file. A person who changed, or a take's own words,
 * need a new clip: those go to the user.
 */
export function repairable(verdict,{takeUsed=false}={}){
 return (verdict?.checks||[]).filter(c=>c.blocking&&c.status==='fail'&&(['required','blank','flash','move','reading'].includes(c.id)||(c.id==='words'&&!takeUsed)));
}

/** The repair round's brief to the builder: only these, with their times; everything else stays. */
export function repairBrief(fixable){
 return 'The finished video was checked against the approved plan and must be fixed before delivery. Fix only these, keep everything else as it is, check, then finish: '
  +fixable.map(c=>(c.times?.length?'at '+c.times[0]+' s, ':'')+c.label+(c.message?' ('+c.message+')':'')).join('; ')+'.';
}
