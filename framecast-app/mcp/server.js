// WyvStudio MCP server.
//
// POST /mcp   Streamable HTTP, stateless: a fresh McpServer per request.
// GET  /healthz
//
// Tools, each a bounded wrapper over /api/developer/v1. This process
// holds no credentials of its own. The client's bearer token (a WyvStudio API
// key, wyv_live_…) is verified by asking the API and then forwarded on every
// call, so authorization, entitlement, quotas and spend limits all live in
// Laravel and are enforced once. Nothing here can do what the key cannot.
//
// Spending is quote-bound: estimate_video returns a quote_id, create_video
// requires it. The API refuses an expired, foreign or reused quote regardless
// of what the assistant claims the user approved.

import { createHash } from 'node:crypto'
import { createMcpExpressApp, mcpAuthMetadataRouter, requireBearerAuth } from '@modelcontextprotocol/express'
import { toNodeHandler } from '@modelcontextprotocol/node'
import { createMcpHandler, getOAuthProtectedResourceMetadataUrl, McpServer, OAuthError, OAuthErrorCode } from '@modelcontextprotocol/server'
import * as z from 'zod/v4'

const PORT = Number(process.env.PORT || 3000)
const API_BASE_URL = (process.env.WYV_API_BASE_URL || 'http://api:8000').replace(/\/$/, '')
const API_HOST_HEADER = process.env.WYV_API_HOST_HEADER || ''
const ALLOWED_HOSTS = (process.env.MCP_ALLOWED_HOSTS || 'localhost,127.0.0.1').split(',').map(s => s.trim()).filter(Boolean)
// Bump whenever the tool set changes: ChatGPT snapshots a plugin's tools per
// reported version and only re-reads them for a new one.
const VERSION = process.env.MCP_VERSION || '1.13.1'

// Annotation policy. readOnlyHint is true only for tools that leave the
// workspace as the user sees it unchanged: reads, previews, and estimates.
// An estimate writes a quote row that expires in ten minutes, spends nothing
// and shows nowhere in the app; that bookkeeping is not a modification of the
// user's environment. Anything the user can see afterwards in WyvStudio
// (a video, an asset, a character, an assistant conversation, a post) is a
// write. destructiveHint marks what cannot be undone: cancelling an operation,
// posting to a social account, overwriting a character (no history), and a character
// image that can replace the character's reference photo.
// openWorldHint marks tools that reach outside WyvStudio for the user: a public
// share link, a social post, or fetching a web page the user names (a product
// link or a URL source). WyvStudio's own AI providers are not open world.
// Reviewed tool by tool against the API on 2026-10-18 after OpenAI's review.
// All three of readOnlyHint, destructiveHint and openWorldHint are stated on
// every tool, including the reads where destructiveHint is trivially false:
// the app directory refuses a tool that leaves any of the three unsaid.
// OAuth discovery. The issuer is the WyvStudio app origin (Laravel serves the
// authorization-server document there); this process serves the
// protected-resource document for the MCP URL. Both unset → bearer keys only.
const OAUTH_ISSUER = (process.env.OAUTH_ISSUER || '').replace(/\/$/, '')
const MCP_PUBLIC_URL = process.env.MCP_PUBLIC_URL || ''
const TOKEN_CACHE_SECONDS = 60
const API_TIMEOUT_MS = 30_000

// Read by ChatGPT and Claude when they connect (owner, 2026-10-09): Weave is the default way to make a video;
// Classic tools only when the user asks for Classic. Assistants picked Classic before because nothing said otherwise.
const INSTRUCTIONS = `WyvStudio makes short branded videos for the user's workspace, spending its credits.

Which tools to use
- Default: Create, where the Creative Director plans and makes the video. For any request to make a video, ad, promo, explainer or tutorial, use weave_start, then weave_status, then weave_approve. Changes to a Create video go through weave_reply, never the Classic edit tools.
- UGC ads (a creator or presenter on camera: testimonial, problem and solution, unboxing, before and after, comparison, green screen, ASMR, day in the life, skit, POV hook, reaction) go to the UGC director: ugc_brief with the user's brief, ugc_reply to answer its question or ask for changes, ugc_make once the user approves the pitch's price, then ugc_status.
- Use the Classic tools (estimate_video, create_video, the get_project/propose_edits/apply_edits editor, export_video, plan_ugc/create_ugc) only when: the user asks for Classic, the composer or a scene-by-scene video; the user (or a skill such as a drama showrunner) already wrote a shot list, which goes to estimate_video as scenes, each made as written; the video is an existing Classic project (a numeric video id); the user wants UGC takes planned shot by shot (an ad analysed with analyze_ugc_reference); or the video is longer than weave_start allows. If unsure, use Create, or the UGC director for a UGC ad.
- Templates: when the user wants to start from an example ("something like your offer ads", "show me templates"), list them with weave_templates (share each watch_url), then weave_from_template with their product, how closely to follow it (exact, similar or inspired) and their photos. It then goes on like weave_start: weave_status, weave_approve.
- A reference video (a link or a clip) can be followed exactly, similarly or loosely: pass reference_match to weave_start when the user said which; otherwise the Creative Director asks.
- If weave_start is refused because Create is unavailable to the workspace, say so and offer the Classic way.
- Video models in Classic: get_capabilities lists animate_models (Seedance, Veo, Kling, HappyWan and others) with each one's resolutions and the credits a 5-second clip costs at each. When the user names a model or resolution, pass it as animate_tier and animate_quality (estimate_video) or tier and quality (an animate edit); otherwise pick one and say which.

Credits
- Call get_capabilities first for the balance and plan.
- weave_start and weave_from_template plan at once and cost a few credits: say so before calling them. Nothing else is charged until the user approves a price.
- Always show the price from weave_approve (step 1) and wait for an explicit yes before step 2. Never approve on the user's behalf.
- ugc_brief and ugc_reply are free. Show the pitch (what it will show, the script, the credits) and call ugc_make only after an explicit yes and the user's confirmation that they have the rights to any real person's likeness or voice used.
- When can_afford is false, do not start the build. Offer what if_short lists (quick effort, a shorter video, fewer paid shots via weave_reply) or the top-up link, and let the user choose.

Timing
- A UGC video usually takes 5 to 15 minutes after ugc_make; check ugc_status every minute or two.
- Planning takes a minute or two; building a Create video usually takes 10 to 20 minutes. Tell the user, and check weave_status every minute or two rather than continuously. Share preview_url and app_url when it is ready.

Undo
- "Undo that" on a Classic video: get_edit_history, say what will be undone, then undo_edit (redo_edit brings it back). For a Create video, use weave_reply to ask for the earlier version.

Publishing
- publish_video posts Classic exports. For a Create video, give the user its app_url to publish from WyvStudio, or weave_share for a watch link.
`

// The ChatGPT directory app connects to /mcp/app (owner, 2026-10-18, after OpenAI's review). It leaves out the tools
// that run a list of operations behind one call (the Classic scene editor's proposals and the in-app assistant's
// plans): the directory wants every action as its own tool. /mcp keeps the full set for custom connectors and Claude.
const APP_EXCLUDED = new Set(['get_project_schema', 'propose_edits', 'apply_edits', 'plan_segments', 'get_segment_plan', 'ask_wyvstudio_assistant', 'apply_assistant_plan'])

// Scoped to what the user asks WyvStudio for; no broad triggers (OpenAI's review asked for the instructions again).
const APP_INSTRUCTIONS = `WyvStudio makes short branded videos and video ads in the user's own WyvStudio workspace.

- plan_video plans a video from the user's description; get_video_plan shows the plan and progress; approve_video_plan shows the price and, only after the user agrees, builds the video; change_video_plan sends the user's changes.
- list_video_templates and plan_video_from_template start a video from an example.
- When the user asks for WyvStudio Classic, use estimate_video and, after the user agrees, create_video.
- For a UGC-style ad with a presenter on camera, use ugc_brief and ugc_reply, then ugc_make after the user agrees, then ugc_status.

Before anything that uses the user's credits, show what it will cost and wait for the user's explicit agreement; never agree on the user's behalf. Planning a video uses a few credits, so say so before calling plan_video or plan_video_from_template. Before using a real person's likeness or voice, ask the user to confirm they have the rights. Post to a social account only after the user confirms the account, caption and time.
`

// The directory app's tool names are plain verbs ("weave" was an internal name; OpenAI's review, 2026-10-18).
// /mcp keeps the old names for existing connections.
const APP_NAMES = {
  weave_start: 'plan_video', weave_from_template: 'plan_video_from_template', weave_templates: 'list_video_templates',
  weave_status: 'get_video_plan', weave_reply: 'change_video_plan', weave_approve: 'approve_video_plan',
  weave_list: 'list_video_plans', weave_share: 'share_planned_video',
}
const APP_TITLES = {
  plan_video: 'Plan a video', plan_video_from_template: 'Plan a video from a template', list_video_templates: 'List video templates',
  get_video_plan: "Get a planned video's plan and progress", change_video_plan: 'Change a planned video',
  approve_video_plan: 'Price and build a planned video', list_video_plans: 'List planned videos', share_planned_video: 'Share a planned video',
}
// The same descriptions in the directory's words: new names, no "default" or broad triggers.
const appText = (text) => String(text)
  .replace('The default way to make any video, including UGC-style ads. ', 'Plans a short branded video or ad. ')
  .replace('Classic only (see the server instructions; Create via weave_start is the default). ', 'For WyvStudio Classic, when the user asks for it. ')
  .replace(/\bweave_[a-z_]+\b/g, (n) => APP_NAMES[n] || n)
  .replace(/\bCreate videos\b/g, 'planned videos').replace(/\bCreate video\b/g, 'planned video')

// ── Developer API client ───────────────────────────────────────────────────

async function api(token, method, path, body) {
  const headers = {
    Authorization: `Bearer ${token}`,
    Accept: 'application/json',
    'X-Wyv-Client': `mcp/${VERSION}`,
  }
  if (API_HOST_HEADER) headers.Host = API_HOST_HEADER
  if (body !== undefined) headers['Content-Type'] = 'application/json'

  const res = await fetch(`${API_BASE_URL}/api/developer/v1${path}`, {
    method,
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
    signal: AbortSignal.timeout(path === '/ugc/reference' || /\/preview$/.test(path) ? 180_000 : API_TIMEOUT_MS),
  })
  let json = null
  try { json = await res.json() } catch { json = null }
  return { status: res.status, json }
}

// Binary results (JPEG previews). Errors still arrive as JSON.
async function apiBytes(token, path) {
  const headers = { Authorization: `Bearer ${token}`, Accept: 'image/jpeg, application/json', 'X-Wyv-Client': `mcp/${VERSION}` }
  if (API_HOST_HEADER) headers.Host = API_HOST_HEADER
  const res = await fetch(`${API_BASE_URL}/api/developer/v1${path}`, { method: 'GET', headers, signal: AbortSignal.timeout(API_TIMEOUT_MS) })
  const type = res.headers.get('content-type') || ''
  if (type.startsWith('image/')) {
    const buf = Buffer.from(await res.arrayBuffer())
    const meta = {}
    for (const [k, v] of res.headers) if (k.startsWith('x-wyv-')) meta[k.slice(6).replace(/-/g, '_')] = /^\d+$/.test(v) ? Number(v) : v
    return { status: res.status, bytes: buf, mimeType: type.split(';')[0], meta }
  }
  let json = null
  try { json = await res.json() } catch { json = null }
  return { status: res.status, json }
}

async function preview(token, path, tool, describe) {
  const started = Date.now()
  let r
  try { r = await apiBytes(token, path) } catch {
    logCall(token, tool, 0, Date.now() - started, 'transport_uncertain')
    return fail(503, { error: { code: 'transport_uncertain', message: 'The preview could not be fetched. Try again.' } })
  }
  logCall(token, tool, r.status, Date.now() - started, r.status >= 300 ? r.json?.error?.code : undefined)
  if (r.status < 200 || r.status >= 300 || !r.bytes) return fail(r.status, r.json)
  const data = { ...r.meta, mime_type: r.mimeType, bytes: r.bytes.length, note: describe }
  const text = data.preview_url
    ? `${JSON.stringify(data)}\nShow the user this picture. If you cannot display the image content above, embed preview_url as an image (it is a JPEG link that expires at preview_expires_at).`
    : JSON.stringify(data)
  return {
    content: [
      { type: 'image', data: r.bytes.toString('base64'), mimeType: r.mimeType },
      { type: 'text', text },
    ],
    structuredContent: data,
  }
}

// ── Bearer verification ────────────────────────────────────────────────────
//
// The API is the authority; this only asks it. Verified tokens are remembered
// for a minute (by hash, never plaintext) so tools/list and a burst of tool
// calls do not each spend a read against the key's rate limit.

const verified = new Map() // sha256(token) -> { plan, until }

const verifier = {
  async verifyAccessToken(token) {
    // A WyvStudio API key, or an OAuth access token issued by the app.
    if (typeof token !== 'string' || !(token.startsWith('wyv_live_') || token.startsWith('wyv_oat_'))) {
      throw new OAuthError(OAuthErrorCode.InvalidToken, 'Expected a WyvStudio API key (wyv_live_…) or OAuth access token.')
    }
    const key = createHash('sha256').update(token).digest('hex')
    const cached = verified.get(key)
    const now = Date.now()
    if (cached && cached.until > now) {
      return authInfo(token, cached.plan)
    }

    const { status, json } = await api(token, 'GET', '/capabilities')
    if (status === 200 && json?.data) {
      verified.set(key, { plan: json.data.plan, until: now + TOKEN_CACHE_SECONDS * 1000 })
      return authInfo(token, json.data.plan)
    }
    verified.delete(key)
    const message = json?.error?.message || `The WyvStudio API answered ${status}.`
    if (status === 401) throw new OAuthError(OAuthErrorCode.InvalidToken, message)
    if (status === 403) throw new OAuthError(OAuthErrorCode.InvalidToken, message)
    throw new OAuthError(OAuthErrorCode.ServerError, message)
  },
}

function authInfo(token, plan) {
  // The bearer helper requires an expiry. Keys do not expire on their own,
  // so this is the verification's lifetime: after it the API is asked again.
  return {
    token,
    clientId: token.startsWith('wyv_oat_') ? 'wyvstudio-oauth' : 'wyvstudio-api-key',
    scopes: ['videos'],
    expiresAt: Math.floor(Date.now() / 1000) + TOKEN_CACHE_SECONDS,
    extra: { plan },
  }
}

// ── Tool results ───────────────────────────────────────────────────────────

function ok(data, extraContent = []) {
  return {
    content: [{ type: 'text', text: JSON.stringify(data, null, 2) }, ...extraContent],
    structuredContent: data,
  }
}

function fail(status, json) {
  const error = json?.error || { code: `http_${status}`, message: `The WyvStudio API answered ${status}.` }
  const lines = [`${error.code}: ${error.message}`]
  if (error.context) lines.push(JSON.stringify(error.context))
  if (status === 429) lines.push('Wait, then retry. Do not retry in a tight loop.')
  if (error.code === 'quote_expired') lines.push('Call estimate_video again for a fresh quote and show it to the user before creating.')
  if (error.code === 'quote_consumed') lines.push('Call get_operation with the original quote or plan id. Do not create replacement paid work.')
  if (error.code === 'insufficient_credits') lines.push('The user needs to add credits in the WyvStudio dashboard before this video can be made.')
  return { isError: true, content: [{ type: 'text', text: lines.join('\n') }], structuredContent: { error, status } }
}

// One JSON line per tool call: what was asked, how the API answered, how
// long it took. The caller is identified by a hash prefix of its token,
// never the token, so a support question ("what did this connection do at
// 14:02?") can be answered from the log without the log being a secret.
function logCall(token, tool, status, ms, errorCode) {
  const caller = createHash('sha256').update(token).digest('hex').slice(0, 12)
  const kind = token.startsWith('wyv_oat_') ? 'oauth' : 'key'
  console.log(JSON.stringify({ ts: new Date().toISOString(), tool, status, ms, caller, kind, ...(errorCode ? { error: errorCode } : {}) }))
}

async function call(token, method, path, body, tool = path) {
  const started = Date.now()
  let response
  try {
    response = await api(token, method, path, body)
  } catch {
    logCall(token, tool, 0, Date.now() - started, 'transport_uncertain')
    return fail(503, { error: { code: 'transport_uncertain', message: 'The connection ended without a confirmed result. The server may still be working. For a paid action, call get_operation with the original quote/plan id or retry the identical request with the same idempotency key. Never obtain a replacement quote just because this call timed out.' } })
  }
  const { status, json } = response
  logCall(token, tool, status, Date.now() - started, status >= 300 ? json?.error?.code : undefined)
  return status >= 200 && status < 300 ? ok(json.data) : fail(status, json)
}

// ── Server per request ─────────────────────────────────────────────────────

const SOURCE_TYPES = ['prompt', 'script', 'url', 'product_description', 'images']
const VISUAL_MODES = ['stock', 'ai_images', 'ai_video', 'waveform']
const ANIMATE_TIERS = ['quick', 'balanced', 'premium', 'seedance_lite', 'seedance_pro', 'veo_fast', 'seedance_25', 'happywan']
const ASPECT_RATIOS = ['9:16', '1:1', '16:9']

function buildServer(token, profile = 'full') {
  const server = new McpServer({ name: 'wyvstudio', version: VERSION }, { instructions: profile === 'app' ? APP_INSTRUCTIONS : INSTRUCTIONS })
  // The directory app's endpoint registers every tool except APP_EXCLUDED.
  if (profile === 'app') {
    const register = server.registerTool.bind(server)
    server.registerTool = (name, config, ...rest) => {
      if (APP_EXCLUDED.has(name)) return undefined
      const appName = APP_NAMES[name] || name
      return register(appName, { ...config, title: APP_TITLES[appName] || config.title, description: appText(config.description) }, ...rest)
    }
  }

  server.registerTool(
    'get_capabilities',
    {
      title: 'WyvStudio capabilities',
      description: 'What this workspace can make and what it costs: plan, credit balance, limits, supported inputs, visual modes and per-scene prices. Call this first, and again if a create is refused for credits or limits.',
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async () => call(token, 'GET', '/capabilities', undefined, 'get_capabilities'),
  )

  // Lookups: what a quote may point at. All read-only and workspace-scoped.
  const lookups = [
    ['get_options', 'Option keys for estimate_video: visual styles with labels, animate tiers, pacing, aspect ratios, platform targets, languages, tone examples, audiogram settings. Read once per conversation.', '/options'],
    ['list_brand_kits', "The workspace's brand kits (colours, fonts, default caption style and voice). Pass an id as brand_kit_id.", '/brand-kits'],
    ['list_channels', "The workspace's channels (defaults for language, platforms, voice, captions, brand kit). Pass an id as channel_id; its defaults apply.", '/channels'],
    ['list_niches', 'Content niches with default style, tone and music mood. Pass an id as niche_id; its defaults fill anything you leave out.', '/niches'],
    ['list_caption_presets', "The workspace's saved caption presets (font, colours, position, animation). Use with the editor caption settings.", '/caption-presets'],
    ['list_characters', "The workspace's reusable AI characters. Pass an id as character_id to feature one in the video.", '/characters'],
  ]
  for (const [name, description, path] of lookups) {
    server.registerTool(name, { title: name.replace(/_/g, ' '), description, annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false } }, async () => call(token, 'GET', path, undefined, name))
  }

  server.registerTool(
    'list_library',
    {
      title: 'List library assets',
      description: "The workspace's uploaded assets by type: images (for source_type images or as references), music tracks (for music_asset_id), videos (footage and demo clips), audio (narration/samples), sound (SFX). 50 per page; use q to search titles.",
      inputSchema: z.object({
        type: z.enum(['image', 'music', 'video', 'audio', 'sound']),
        page: z.number().int().min(1).optional(),
        q: z.string().max(120).optional().describe('Title search.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ type, page, q }) => call(token, 'GET', `/library?${new URLSearchParams({ type, ...(page ? { page: String(page) } : {}), ...(q ? { q } : {}) })}`, undefined, 'list_library'),
  )

  server.registerTool(
    'list_voices',
    {
      title: 'List narration voices',
      description: 'The voices a video can be narrated in: WyvStudio\'s catalogue plus this workspace\'s own voices and clones, each with language, gender and credits per scene. Pass a voice id to estimate_video as voice_id. Omit it for the default voice.',
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async () => call(token, 'GET', '/voices', undefined, 'list_voices'),
  )

  server.registerTool(
    'estimate_video',
    {
      title: 'Estimate a Classic video',
      description: 'Classic only (see the server instructions; Create via weave_start is the default). Price a scene-by-scene video before making it. Returns a quote_id with the credit range (min/max; breakdown.notes says how it adds up, and breakdown.lip_sync is the cost of spoken lines), scene count, balance, whether the workspace can afford it, and "chosen": the brand kit, channel, niche, character, music and voice it resolved to, by name. Show the quote and the choices to the user; create_video needs the quote_id and the quote expires in 10 minutes. You may pick styles, kits, channels, niches and voices yourself from the list_* tools when the user has not named one. Nothing is built or charged by estimating.',
      inputSchema: z.object({
        scenes: z.array(z.object({
          line: z.string().max(1000).optional().describe('What is said in this shot, word for word (dialogue or narration). Leave out for a silent shot.'),
          visual: z.string().min(3).max(2000).describe('The shot: who is in frame, the action, the setting, the camera (size, angle, lens, movement) and the light. This becomes the scene\'s picture prompt.'),
          character_id: z.number().int().optional().describe('From list_characters: the character in this shot, kept the same across shots.'),
          character_ids: z.array(z.number().int()).max(3).optional().describe('From list_characters: everyone in a two- or three-person shot. Each keeps their own face and clothes; the first leads. Use instead of character_id when more than one person is on screen.'),
          delivery: z.enum(['spoken', 'narration']).optional().describe('spoken: the character on screen says the line (ai_video only). On HappyWan the clip says it itself, with no lip-sync and nothing extra, and the clip is lengthened to fit the line. On other models it is lip-synced to their voice (adds 12 credits a second). narration: a voiceover. Default: spoken when the shot has a character and a line, else narration. Frame spoken shots on the speaker (close-up or over-the-shoulder).'),
          spoken_voice: z.enum(['ours', 'model']).optional().describe('HappyWan spoken lines only. ours (default): the character\'s voice is sent as the clip\'s audio reference, so they sound the same in every shot. model: HappyWan picks a voice from the prompt.'),
          voice_id: z.string().max(255).optional().describe('From list_voices: who says the line. Give each character their own voice.'),
          duration_seconds: z.number().int().min(2).max(30).optional().describe('The clip length. Default: long enough to say the line.'),
          motion: z.string().max(1000).optional().describe('ai_video only: how the shot moves (camera move and action).'),
          label: z.string().max(120).optional(),
        })).min(1).max(60).optional().describe('A shot list, made exactly as given: one scene per shot, in order, each with its own line, picture, character, voice, length and motion. Use it when the user or a skill already wrote the shots (a drama episode, a storyboard). source_type and content are then not needed; the lines are said word for word, and the quote is priced scene by scene.'),
        source_type: z.enum(SOURCE_TYPES).optional().describe('Not needed with scenes. "prompt": a brief WyvStudio writes a script from. "script": narration used as-is. "url": a web page or article text. "product_description": copy to sell a product. "images": 1–15 library images become the scenes (needs image_asset_ids and a prompt in content).'),
        content: z.string().min(10).max(10000).optional().describe('The prompt, script, URL/article text, or product description. Not needed with scenes.'),
        image_asset_ids: z.array(z.number().int()).min(1).max(15).optional().describe('source_type images only: ids from list_library type image.'),
        visual_mode: z.enum(VISUAL_MODES).describe('"stock": licensed footage (cheapest). "ai_images": AI stills per scene. "ai_video": AI stills animated (most expensive; needs animate_tier). "waveform": audiogram over a background.'),
        visual_style: z.string().max(64).optional().describe('AI modes only: a style key from get_options (e.g. cinematic, watercolor, anime).'),
        custom_visual_style: z.string().max(500).optional().describe('AI modes only: free-text art direction.'),
        audiogram: z.object({ style: z.string().max(64).optional(), color: z.string().max(16).optional(), bg: z.string().max(32).optional() }).optional().describe('waveform only.'),
        duration_seconds: z.number().int().min(5).max(600).optional().describe('Target length. Default 60. Capped by the plan (see get_capabilities).'),
        animate_tier: z.enum(ANIMATE_TIERS).optional().describe('ai_video only: the video model. seedance_25 = Seedance 2.5, veo_fast = Veo 3.1 Fast, happywan = HappyWan (Alibaba; 480p, 720p or 1080p, sound, 2 to 30 s), premium = Kling 2.1, balanced = Hailuo 2.3, quick = Wan 2.5. Each one\'s resolutions and prices: animate_models in get_capabilities.'),
        animate_quality: z.string().max(16).optional().describe('ai_video only: the model\'s resolution (e.g. "480p", "720p", "1080p") or Kling mode, from animate_models in get_capabilities. Default: the model\'s default.'),
        animation_pacing: z.enum(['short', 'long']).optional().describe('ai_video only: shorter or longer motion clips per scene.'),
        aspect_ratio: z.enum(ASPECT_RATIOS).optional().describe('Default 9:16 (vertical).'),
        tone: z.string().max(64).optional().describe('Narration tone, e.g. "friendly", "authoritative".'),
        title: z.string().max(255).optional().describe('A working title for the project in the dashboard.'),
        content_goal: z.string().max(255).optional().describe('What the video is for, e.g. "drive sign-ups for the free trial".'),
        voice_id: z.string().max(255).optional().describe('A voice id from list_voices. Omit for the default voice.'),
        brand_kit_id: z.number().int().optional().describe('From list_brand_kits.'),
        channel_id: z.number().int().optional().describe('From list_channels; its defaults apply.'),
        niche_id: z.number().int().optional().describe('From list_niches; fills tone, style and music you leave out.'),
        character_id: z.number().int().optional().describe('From list_characters.'),
        music_asset_id: z.number().int().optional().describe('Background music, from list_library type music. Leave out for no music (the default).'),
        languages: z.array(z.string()).min(1).max(5).optional().describe('Language codes from get_options; first is the narration language. Default en.'),
        platform_target: z.string().optional().describe('From get_options, e.g. youtube_shorts, tiktok, instagram_reels.'),
        allow_script_edit: z.boolean().optional().describe('Let WyvStudio lightly edit a provided script for pacing.'),
        captions: z.boolean().optional().describe('Words on screen; off by default. true to show the spoken words as captions.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async (args) => call(token, 'POST', '/quotes', args, 'estimate_video'),
  )

  server.registerTool(
    'create_video',
    {
      title: 'Classic: create a video from a quote',
      description: 'Starts making the video that estimate_video quoted. SPENDS CREDITS, up to the quote\'s max. Only call after the user has seen the quote and agreed. Returns immediately with a video id and status "generating"; poll get_video_status every 15–30 seconds. Rendering takes a few minutes. The same quote_id cannot start a second video.',
      inputSchema: z.object({
        quote_id: z.string().describe('From estimate_video.'),
        idempotency_key: z.string().max(128).optional().describe('Optional. A retry with the same key returns the same video instead of making another. Defaults to the quote_id, which is already single-use.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true },
    },
    async ({ quote_id, idempotency_key }) => call(token, 'POST', '/videos', { quote_id, idempotency_key: idempotency_key || quote_id }, 'create_video'),
  )

  server.registerTool('upload_asset', {
    title: 'Upload media to the workspace',
    description: 'Upload actual file bytes as base64, at most 8 MiB decoded. Supports JPEG/PNG/WebP, MP3/WAV/M4A/OGG/FLAC, MP4/MOV/WebM. Never invent bytes or pass a URL. For larger files, use authenticated multipart POST /api/developer/v1/assets (100 MiB limit). Returns asset id; poll get_asset for transcription. Upload is free; video generation is separately quoted. Client must have access to the file bytes.',
    inputSchema: z.object({ title: z.string().max(255), asset_type: z.enum(['image', 'audio', 'music', 'sound', 'video']), content_base64: z.string().min(1).max(11184812) }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
  }, async args => call(token, 'POST', '/assets', args, 'upload_asset'))
  server.registerTool('get_asset', {
    title: 'Read media and transcription status',
    description: 'Read an owned asset and its transcription status. To attach narration, propose_edits with op use_narration, scene_id, asset_id and mode audio_only (keep script) or audio_and_script (replace script with completed transcript). Show the proposal before applying it.',
    inputSchema: z.object({ asset_id: z.number().int() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ asset_id }) => call(token, 'GET', `/assets/${asset_id}`, undefined, 'get_asset'))
  server.registerTool('clone_voice', {
    title: 'Create a reusable cloned voice',
    description: 'Register an uploaded audio sample as a new zero-shot voice. Ask the user to confirm permission to clone and use the speaker’s voice; only then pass consent true. Synchronous: returned active voice is ready, with no training job. Plan clone allowance applies. Repeating the same source asset reuses the clone. Registration is free; narration generation requires a separate approved quote. Select an existing clone via list_voices instead of creating it again.',
    inputSchema: z.object({ name: z.string().max(80), source_asset_id: z.number().int(), consent: z.literal(true) }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async args => call(token, 'POST', '/voices/clone', args, 'clone_voice'))
  server.registerTool('preview_voice', {
    title: 'Preview a voice',
    description: 'Free fixed preview. For cloned voices this plays the original SOURCE SAMPLE, not newly synthesized clone audio. To hear generated narration, quote regenerate_voice on a scene. voice_id is the string id from list_voices.',
    inputSchema: z.object({ voice_id: z.string().max(150) }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async args => call(token, 'POST', '/voices/preview', args, 'preview_voice'))
  server.registerTool('save_voice', {
    title: 'Save a reusable voice profile',
    description: 'Save an accessible catalogue voice in this workspace, or return its existing profile. Free. Does not clone a speaker or accept arbitrary provider ids. The returned voice_profile_id is the numeric editor profile id; id is the string narration voice id.',
    inputSchema: z.object({ name: z.string().max(80), voice_id: z.string().max(150) }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async args => call(token, 'POST', '/voices', args, 'save_voice'))

  // ── Characters: create, update, quote-bound images. Listing is list_characters.
  server.registerTool(
    'create_character',
    {
      title: 'Create a character',
      description: "Create a reusable AI character for videos and UGC ads, from a description and/or 1–8 library reference images (list_library type image). Free. CONSENT: if reference images show a real person, ask the user to confirm they have that person's consent and pass consent: true. Plan limits on the number of characters apply.",
      inputSchema: z.object({
        name: z.string().max(120),
        description: z.string().max(2000).optional().describe('Appearance, age, vibe, setting.'),
        reference_asset_ids: z.array(z.number().int()).max(8).optional(),
        consistency_method: z.enum(['quick', 'lora']).optional(),
        identity_strength: z.enum(['subtle', 'balanced', 'strong', 'locked']).optional(),
        consent: z.boolean().optional().describe('Required with reference images.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async (args) => call(token, 'POST', '/characters', args, 'create_character'),
  )
  server.registerTool(
    'update_character',
    {
      title: 'Update a character',
      description: 'Change a character\'s name, description, references, consistency method or identity strength. Free.',
      inputSchema: z.object({
        consent: z.boolean().optional().describe('Required true when adding or replacing reference photos. Ask the user for rights and likeness consent first.'),
        character_id: z.number().int(),
        name: z.string().max(120).optional(),
        description: z.string().max(2000).optional(),
        reference_asset_ids: z.array(z.number().int()).max(8).optional(),
        consistency_method: z.enum(['quick', 'lora']).optional(),
        identity_strength: z.enum(['subtle', 'balanced', 'strong', 'locked']).optional(),
      }),
      annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false },
    },
    async ({ character_id, ...rest }) => call(token, 'PATCH', `/characters/${character_id}`, rest, 'update_character'),
  )
  server.registerTool(
    'estimate_character_image',
    {
      title: 'Estimate a character image',
      description: 'Price one generated image of a character (a new look, or a new reference photo). Returns a quote_id (10 minutes). Cheaper without a reference photo; with one, the image is generated to match it.',
      inputSchema: z.object({
        character_id: z.number().int(),
        prompt: z.string().max(2000).describe('What the image should show.'),
        style: z.string().max(64).optional().describe('A style key from get_options; default photorealistic.'),
        model_key: z.enum(['nano-banana-pro', 'nano-banana', 'gpt-image-2', 'gpt-image-1']).optional(),
        aspect_ratio: z.enum(['9:16', '1:1', '16:9']).optional(),
        quality: z.enum(['low', 'medium', 'high']).optional(),
        set_as_reference: z.boolean().optional().describe('Make the result the character\'s reference photo.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ character_id, ...rest }) => call(token, 'POST', `/characters/${character_id}/images/quotes`, rest, 'estimate_character_image'),
  )
  server.registerTool(
    'estimate_character_reference_edit',
    {
      title: 'Estimate an edit to a character\'s reference photo',
      description: 'Price an AI edit of the character\'s uploaded reference photo: same person, pose and framing, changed only as instructed (outfit, background, hair, expression, product in hand). The result becomes the new reference photo unless set_as_reference is false. Returns a quote_id (10 minutes); generate it with create_character_image and poll get_character_image. Refuses with no_reference when the character has no photo yet.',
      inputSchema: z.object({
        character_id: z.number().int(),
        instruction: z.string().max(2000).describe('What to change, e.g. "navy blazer, plain white background".'),
        model_key: z.enum(['nano-banana', 'nano-banana-pro', 'gpt-image-2']).optional().describe('Default nano-banana, the edit rate.'),
        aspect_ratio: z.enum(['9:16', '1:1', '16:9']).optional(),
        set_as_reference: z.boolean().optional().describe('Default true.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ character_id, instruction, ...rest }) => call(token, 'POST', `/characters/${character_id}/images/quotes`, { ...rest, prompt: instruction, mode: 'edit_reference' }, 'estimate_character_reference_edit'),
  )
  server.registerTool(
    'create_character_image',
    {
      title: 'Generate the quoted character image',
      description: 'SPENDS CREDITS (the quote\'s amount). Only after the user agreed. Returns a generation id; poll get_character_image every 10 seconds.',
      inputSchema: z.object({ character_id: z.number().int(), quote_id: z.string(), idempotency_key: z.string().max(128).optional() }),
      annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false },
    },
    async ({ character_id, quote_id, idempotency_key }) => call(token, 'POST', `/characters/${character_id}/images`, { quote_id, idempotency_key: idempotency_key || quote_id }, 'create_character_image'),
  )
  server.registerTool(
    'get_character_image',
    {
      title: 'Check a character image',
      description: 'Status of a character image generation: generating, completed (with the image asset) or failed.',
      inputSchema: z.object({ character_id: z.number().int(), generation_id: z.number().int() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ character_id, generation_id }) => call(token, 'GET', `/characters/${character_id}/images/${generation_id}`, undefined, 'get_character_image'),
  )

  // ── UGC ads: plan → estimate → create, priced and gated exactly like the app.
  const segment = z.object({
    kind: z.enum(['on_camera', 'b_roll', 'reaction']),
    script_text: z.string().max(1500).nullable().optional(),
    seconds: z.number().min(1).max(60),
    visual_brief: z.string().max(1000),
    voice_direction: z.string().max(500).nullable().optional(),
    motion_prompt: z.string().max(1000).nullable().optional(),
    headline: z.string().max(180).nullable().optional(),
    source: z.enum(['upload', 'stock', 'generate']).nullable().optional(),
    asset_id: z.number().int().nullable().optional(),
  }).passthrough()

  server.registerTool('analyze_ugc_reference', {
    title: 'Analyze a UGC reference', description: 'Read an uploaded workspace video/audio into shape and beats for plan_ugc.reference. Planning inspiration, not My Footage recreation. No customer credits. May take time; do not start paid generation before the analysis is returned.',
    inputSchema: z.object({ asset_id: z.number().int().positive() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
  }, async args => call(token, 'POST', '/ugc/reference', args, 'analyze_ugc_reference'))
  server.registerTool('estimate_presenter_preview', {
    title: 'Quote a presenter preview', description: 'Quote a generated portrait inspired by a character. Ask for likeness rights/consent first. Not the final video identity or a guaranteed match.',
    inputSchema: z.object({ character_id: z.number().int(), consent: z.literal(true) }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
  }, async ({ character_id, ...args }) => call(token, 'POST', `/ugc/characters/${character_id}/preview/quotes`, args, 'estimate_presenter_preview'))
  server.registerTool('create_presenter_preview', {
    title: 'Generate the approved presenter preview', description: 'Spends the quoted credits. Only after approval. Reuse the same quote/idempotency key after a timeout; a pending response means wait, not start a replacement.',
    inputSchema: z.object({ character_id: z.number().int(), quote_id: z.string(), idempotency_key: z.string().max(128).optional() }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ character_id, quote_id, idempotency_key }) => call(token, 'POST', `/ugc/characters/${character_id}/preview`, { quote_id, idempotency_key: idempotency_key || quote_id }, 'create_presenter_preview'))

  // The UGC Creative Director (MCP-BRIEF, owner 2026-10-15): the app's own UGC chat, brief in, pitch and price out.
  const UGC_TYPES = ['auto', 'testimonial', 'problem_solution', 'green_screen', 'before_after', 'unboxing', 'comparison', 'pov_hook', 'asmr', 'day_in_life', 'skit', 'listicle', 'founder_story', 'reaction']
  const ugcMessage = {
    type: z.enum(UGC_TYPES).optional().describe('The kind of UGC ad; "auto" (default) lets the director choose.'),
    aspect: z.enum(['9:16', '1:1', '16:9']).optional().describe('Shape. 9:16 by default; 1:1 is made on Seedance (up to 30 s); green screen and splits are always 9:16.'),
    length: z.number().int().min(5).max(60).optional().describe('About how many seconds.'),
    link: z.string().url().max(2000).optional().describe('A product page: its photos and facts are read.'),
    attachments: z.array(z.object({ asset_id: z.number().int(), role: z.enum(['product', 'footage', 'sample', 'background', 'left', 'right']).optional() })).max(20).optional()
      .describe('Library files (upload_asset first): product photos, footage to cut in, a sample ad, a green screen background, or the left and right of a split.'),
    character_ids: z.array(z.number().int()).max(5).optional().describe('Presenters from list_characters; a skit uses two. Omit to let the director cast.'),
  }
  server.registerTool(
    'ugc_brief',
    {
      title: 'UGC ad: brief the director',
      description: 'Start a UGC ad with the user\'s brief (product, audience, angle, any script, how names are said). The director answers with one question (answer it with ugc_reply, offering suggested_answers) or a pitch: what the video shows, its script, the presenter and model, and the credits. Free. Show the pitch to the user; change it with ugc_reply; make it with ugc_make.',
      inputSchema: z.object({ text: z.string().min(1).max(4000), ...ugcMessage }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true },
    },
    async (args) => call(token, 'POST', '/ugc/chats', args, 'ugc_brief'),
  )
  server.registerTool(
    'ugc_reply',
    {
      title: 'UGC ad: reply to the director',
      description: 'Answer the director\'s question, or ask for changes to the pitch ("make her older", "shorter", "say Lumora as loo-MOR-ah"). Returns the next question or a revised pitch. Free.',
      inputSchema: z.object({ chat_id: z.string().uuid(), text: z.string().min(1).max(4000), ...ugcMessage }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true },
    },
    async ({ chat_id, ...args }) => call(token, 'POST', `/ugc/chats/${chat_id}/messages`, args, 'ugc_reply'),
  )
  server.registerTool(
    'ugc_make',
    {
      title: 'UGC ad: make the pitched video',
      description: 'Makes the video the pitch describes. SPENDS the pitch\'s credits, held as it starts and given back if it does not deliver. Only after the user has seen the pitch and price and said yes, and confirmed they have the rights to any real person\'s likeness or voice (consent). message_id is the pitch\'s. model picks another of the pitch\'s other_models. music adds a music bed to a POV hook or reaction (+2 credits). Then poll ugc_status.',
      inputSchema: z.object({
        chat_id: z.string().uuid(), message_id: z.number().int(),
        consent: z.boolean().describe('True only after the user confirmed likeness and voice rights.'),
        model: z.enum(['auto', 'seedance25', 'omni', 'veo']).optional(),
        music: z.boolean().optional(),
        idempotency_key: z.string().max(128).optional().describe('Defaults to the pitch: calling twice makes one video.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ chat_id, model, ...args }) => call(token, 'POST', `/ugc/chats/${chat_id}/make`, { ...args, engine: model || 'auto' }, 'ugc_make'),
  )
  server.registerTool(
    'ugc_status',
    {
      title: 'UGC ad: status',
      description: 'The chat\'s last director message and every video it started: status (generating, ready, failed) and, when ready, a link to watch it.',
      inputSchema: z.object({ chat_id: z.string().uuid() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ chat_id }) => call(token, 'GET', `/ugc/chats/${chat_id}`, undefined, 'ugc_status'),
  )

  server.registerTool(
    'plan_ugc',
    {
      title: 'Classic UGC Ads: plan an ad',
      description: 'Classic UGC Ads, for takes to test side by side (several actors or hooks). For a single UGC ad use ugc_brief (the UGC director). Turn a script or a brief into a shot plan for a UGC-style ad: shots with kind (on_camera, b_roll, reaction), narration, seconds and visual direction, plus the format it chose. Free. Pass the returned format and segments to estimate_ugc unchanged. Formats: direct_camera (one continuous talking take), demo, story, reaction, text_led; "auto" lets the planner pick. Optionally ask for alternate openings with variants_count.',
      inputSchema: z.object({
        script: z.string().max(1500).optional().describe('The narration, if the user has one.'),
        context: z.string().max(1500).optional().describe('Or a brief: product, audience, angle.'),
        product: z.string().max(200).optional(),
        format: z.enum(['auto', 'direct_camera', 'demo', 'story', 'reaction', 'text_led']).default('auto'),
        duration_seconds: z.number().int().min(5).max(180),
        language: z.string().optional(),
        footage_asset_ids: z.array(z.number().int()).max(40).optional().describe('Library images/videos the plan may cut to (list_library).'),
        reference: z.object({ shape: z.string().max(300).optional(), beats: z.array(z.object({ role: z.string().max(24), does: z.string().max(300).optional(), on_screen: z.string().max(300).optional(), start: z.number().optional(), end: z.number().optional() })).max(8).optional() }).optional().describe('Shape and beats from analyze_ugc_reference.'),
        variants_count: z.number().int().min(2).max(6).optional(),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async (args) => call(token, 'POST', '/ugc/plans', args, 'plan_ugc'),
  )

  server.registerTool(
    'estimate_ugc',
    {
      title: 'Classic UGC Ads: estimate',
      description: 'Price a plan from plan_ugc and get a quote_id (10 minutes). mode "composed": each shot generated and cut together, with one or more characters from list_characters (needs character_ids unless every shot is b_roll). mode "one_shot": a single continuous AI presenter take from a description or a character. CONSENT: before calling, ask the user to confirm they have the right to use any real person\'s likeness or voice in the ad, and pass consent: true only if they say so. Returns credits, takes used against the monthly allowance, and can_afford.',
      inputSchema: z.object({
        mode: z.enum(['composed', 'one_shot']),
        format: z.enum(['direct_camera', 'demo', 'story', 'reaction', 'text_led']),
        segments: z.array(segment).min(1).max(12).describe('From plan_ugc, unchanged.'),
        variants: z.array(z.object({ label: z.string().max(40).optional(), segments: z.array(segment).min(1).max(12) })).max(5).optional(),
        character_ids: z.array(z.number().int()).max(5).optional().describe('composed: presenters, from list_characters.'),
        character_id: z.number().int().optional().describe('one_shot: the presenter, from list_characters.'),
        cast_style: z.enum(['exact', 'variant']).optional(),
        voice_key: z.string().max(64).optional().describe('Composed only: Gemini catalogue key such as Kore. Cloned voices unsupported. One-shot always uses native speech.'),
        quality: z.enum(['draft', 'full']).optional().describe('one_shot: draft is 480p and cheaper.'),
        presenter_description: z.string().max(400).optional().describe('one_shot without a character: who presents.'),
        product_asset_id: z.number().int().optional().describe('A library image of the product.'),
        product_asset_ids: z.array(z.number().int()).max(5).optional().describe('one_shot: multiple product reference images already in the library.'),
        demo_asset_id: z.number().int().optional().describe('one_shot: a ≤30s library video to embed as the demo.'),
        setting: z.string().max(300).optional(),
        product: z.string().max(200).optional(),
        tone: z.string().max(200).optional(),
        aspect_ratio: z.enum(['9:16', '1:1', '16:9']).optional(),
        language: z.string().optional(),
        title: z.string().max(120).optional(),
        engine: z.enum(['seedance25', 'omni', 'veo', 'veo_hq']).optional().describe('one_shot video model. Default seedance25: one smooth take up to 30 s, a cast presenter rendered as a close look-alike from a description (Omni is used instead past 30 s). omni: the exact cast presenter, filmed in shots. veo: Veo 3.1 Fast. veo_hq: Veo 3.1, premium, exact presenter. Prices differ: the quote shows the one chosen.'),
        wardrobe: z.string().max(160).optional().describe('one_shot: what the presenter wears in this ad, e.g. "a rust ribbed knit sweater". With a character and setting_key, the presenter is dressed for the ad in that place and kept so in every shot.'),
        setting_key: z.enum(['kitchen', 'bathroom', 'bedroom', 'sofa', 'home_desk', 'hallway_mirror', 'car', 'street', 'park', 'beach', 'hotel_room', 'boutique', 'fitting_room', 'salon', 'market', 'gym', 'yoga_mat', 'run', 'cafe', 'office', 'restaurant', 'workshop', 'studio', 'balcony']).optional().describe('one_shot: where it is filmed. Preferred over the free-text setting.'),
        pronunciations: z.string().max(600).optional().describe('How to say names, one per line, e.g. "Lumora: loo-MOR-ah".'),
        consent: z.boolean().describe('True only after the user confirmed likeness/voice rights.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async (args) => call(token, 'POST', '/ugc/quotes', args, 'estimate_ugc'),
  )

  server.registerTool(
    'create_ugc',
    {
      title: 'Classic UGC Ads: create the quoted takes',
      description: 'Starts the takes an estimate_ugc quote described. SPENDS CREDITS and uses monthly takes. Only after the user has seen the quote and agreed. Returns one video id per take; poll each with get_video_status and fetch with get_video_result.',
      inputSchema: z.object({
        quote_id: z.string(),
        idempotency_key: z.string().max(128).optional().describe('Defaults to the quote_id.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ quote_id, idempotency_key }) => call(token, 'POST', '/ugc/videos', { quote_id, idempotency_key: idempotency_key || quote_id }, 'create_ugc'),
  )

  server.registerTool(
    'get_ugc_allowance',
    {
      title: 'UGC takes allowance',
      description: 'Whether UGC ads are enabled on this plan, takes used and remaining this month, and the per-run and per-take limits.',
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async () => call(token, 'GET', '/ugc/allowance', undefined, 'get_ugc_allowance'),
  )

  // ── Editing: read → propose → apply, with a revision precondition.
  server.registerTool(
    'get_project',
    {
      title: 'Read a video project',
      description: 'The full editable state of a video: revision, project settings, ordered scenes with every setting and a readiness block (script, visual, voice, animation, in-progress, errors, locked fields), hook options, warnings (a cast member whose reference picture fights the video style, such as a 3D render in a realistic film: fix the reference before making their pictures or clips), and the latest export with its freshness. Read this before proposing edits. A proposal is refused at apply only when the scenes it touches (or the whole video, for reordering and adding) really changed; renders landing elsewhere do not refuse it.',
      inputSchema: z.object({ video_id: z.number().int() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id }) => call(token, 'GET', `/videos/${video_id}/project`, undefined, 'get_project'),
  )
  server.registerTool(
    'get_project_schema',
    {
      title: 'What can be edited',
      description: 'The operations available on this video (and why any is not), the scene settings that update_scene accepts, enums for styles, tiers, rewrite modes and caption/motion settings, and the plan\'s limits. settings_schema describes typed fields, ranges, defaults, null and merge behavior, provider limitations, locks, stale state and animation quality/engines.',
      inputSchema: z.object({ video_id: z.number().int() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id }) => call(token, 'GET', `/videos/${video_id}/project/schema`, undefined, 'get_project_schema'),
  )
  server.registerTool(
    'propose_edits',
    {
      title: 'Propose edits',
      description: 'Validate a list of changes against the project\'s current revision and price the ones that spend credits (regenerate_voice, generate_image, edit_image, animate, regenerate_music). Returns a proposal_id (10 minutes), each change with its max credits, and the total. Nothing is applied. Show the user the changes and the total; apply_edits needs the proposal_id. Ops: update_scene {scene_id, settings}, reorder_scenes {scene_ids}, add_scene {...}, duplicate_scene, rewrite_scene {scene_id, mode}, regenerate_voice, swap_visual {scene_id, visual_asset_id|query}, generate_image {scene_id, model_key?, style?, prompt_override?}, edit_image {scene_id, instruction}, animate {scene_id, tier, quality?, duration_seconds?, motion_prompt?, with_sound? (the clip makes its own ambience and effects on HappyWan, Veo, Seedance 2.5), image_mode? (reference: made from reference_asset_ids, character or place sheets, up to 9 on HappyWan and 4 on other models, with no still), reference_asset_ids?, speak_voiceover? (with image_mode reference on HappyWan: the people say the scene voiceover on screen, every voice in it, so one clip holds a whole exchange; give who says what and the cut seconds in motion_prompt, up to 4000 characters), voice_sample_asset_id? (an uploaded or voiced audio asset, 5 to 15 s of one speaker voice, with image_mode reference on HappyWan: the people say the lines written in motion_prompt in that voice; reuse the same sample in every take to keep a character voice steady; not with speak_voiceover), voice_sample_asset_ids? (2 to 4 samples for several speakers, in the order motion_prompt names them: audio 1 = the first speaker named)}, cancel_animation, revert_animation, regenerate_music {scene_id, mood}, update_project {...}, generate_hooks, use_animation_history {scene_id, asset_id}, use_dialogue {scene_id, line_scene_ids (in speaking order), gap_seconds?} (free: joins the voiced lines of those scenes into this scene voiceover and returns the start and end second of each line), clip_sound {scene_id, mode: off|under|only} (what a video scene plays: off = the voiceover only with the clip muted, under = the clip sound quietly under it, only = the clip sound instead; off keeps a clip picture with the exact voiceover when the clip re-spoke the lines), add_segments {plan_id, after_scene_id?} (makes a ready plan_segments plan into scenes, one per segment, each animated on HappyWan with its planned prompt, pictures and voice samples; priced as the plan; propose it alone), rerecord_all {scene_ids?}, restyle_all {style, scene_ids?, model_key?, custom_visual_style?}, animate_all {tier, scene_ids?, source_asset_id?, quality?, duration_seconds?, motion_prompt?, consent?}. Bulk actions must be proposed alone; preview includes eligibility, skips, per-scene costs and sharing. rewrite_scene is DIRECT APPLY after approval, not a preview. For reviewed text use update_scene.script_text. Image overrides configure a render that saves its prompt/style/model on success. Consult get_project_schema before configuring settings.',
      inputSchema: z.object({
        video_id: z.number().int(),
        revision: z.string().describe('From get_project.'),
        changes: z.array(z.object({ op: z.string() }).passthrough()).min(1).max(30),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ video_id, ...rest }) => call(token, 'POST', `/videos/${video_id}/proposals`, rest, 'propose_edits'),
  )
  server.registerTool(
    'plan_segments',
    {
      title: 'Plan a film scene as segments',
      description: 'Turn a scene script (a screenplay page, a few lines of dialogue and action) into HappyWan segments the way film makers write them: as few clips as possible (up to 30 s each), cut only where an action lands or a reply finishes, each clip with its shots at exact seconds, who stands where at 0 s, who says what in which time window, and the same cast, place, look, light and sound text word for word in every clip so they match. Every line is checked to fit its window (about 2.5 to 3 words a second) before anything is paid. Free; ready in a minute or two: read it with get_segment_plan. Give each speaking character a voice_sample_asset_id (5 to 15 s of their voice) to keep their voice the same in every clip. Nothing is made until add_segments is proposed and applied.',
      inputSchema: z.object({
        video_id: z.number().int(),
        script: z.string().min(20).max(12000).describe('The scene: action and dialogue, in screenplay form or plain prose. The words of the lines are kept.'),
        look: z.string().max(400).describe('One line for the whole film, pasted into every clip, e.g. "Photorealistic live-action period film, Marseille 1815. Real actors, not 3D."'),
        cast: z.array(z.object({
          character_id: z.number().int().describe('From list_characters; their description and reference picture go to every clip they appear in.'),
          voice_sample_asset_id: z.number().int().optional().describe('An audio asset of this character speaking, 5 to 15 s; reused in every clip so the voice stays the same.'),
        })).max(8).optional(),
        extras: z.array(z.object({
          key: z.string().max(40).describe('A short name the plan uses, e.g. "crew".'),
          asset_id: z.number().int().describe('An image in the workspace.'),
          text: z.string().max(300).describe('What it is, e.g. "the Pharaon\'s crew lineup" or "the harbour quay".'),
          kind: z.enum(['group', 'place']).optional().describe('group (default): any extra of this kind is one of these people; place: the location itself.'),
        })).max(4).optional().describe('Extra pictures: a lineup of the crowd or crew, a location board.'),
        place: z.string().max(600).optional().describe('The place, pasted into every clip.'),
        light: z.string().max(300).optional().describe('Light for the whole scene; written for you when left out.'),
        sound: z.string().max(300).optional().describe('Ambience and effects, and whether there is music; written for you when left out.'),
        quality: z.enum(['480p', '720p', '1080p']).optional().describe('HappyWan resolution (default 720p).'),
        narrator_voice_id: z.string().max(150).optional().describe('From list_voices, for any narration over the picture.'),
        notes: z.string().max(2000).optional().describe('What to change, when revising a plan.'),
        revise_plan_id: z.string().max(40).optional().describe('An earlier plan to revise with notes.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ video_id, ...rest }) => call(token, 'POST', `/videos/${video_id}/segment-plans`, rest, 'plan_segments'),
  )
  server.registerTool(
    'get_segment_plan',
    {
      title: 'Read a segment plan',
      description: 'A plan from plan_segments: status (planning, ready or failed), each segment with its seconds, shots, dialogue windows, pictures, voice samples, full prompt and credits, the total, and the line-fit check (issues block making it; warnings do not). Show the user the segments, warnings and total; on their yes, propose_edits with {op: "add_segments", plan_id} and apply_edits. To change it, plan_segments again with revise_plan_id and notes.',
      inputSchema: z.object({ video_id: z.number().int(), plan_id: z.string() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id, plan_id }) => call(token, 'GET', `/videos/${video_id}/segment-plans/${plan_id}`, undefined, 'get_segment_plan'),
  )
  server.registerTool(
    'apply_edits',
    {
      title: 'Apply a proposal',
      description: 'Apply the changes in a proposal, in order, through the editor. SPENDS CREDITS up to the proposal\'s total. Refuses with revision_conflict if the project changed since the proposal. Returns each change\'s result (partial failures included) and the new revision. Only after the user agreed.',
      inputSchema: z.object({ video_id: z.number().int(), proposal_id: z.string(), idempotency_key: z.string().max(128).optional() }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id, proposal_id, idempotency_key }) => call(token, 'POST', `/videos/${video_id}/proposals/${proposal_id}/apply`, { idempotency_key: idempotency_key || proposal_id }, 'apply_edits'),
  )
  server.registerTool(
    'export_video',
    {
      title: 'Export a video',
      description: 'Render a new export of the current state, in one or more aspect ratios. Uses the plan\'s export allowance, not credits. Poll get_video_status; get_video_result returns the newest completed export.',
      inputSchema: z.object({ video_id: z.number().int(), aspect_ratios: z.array(z.enum(['9:16', '1:1', '4:5', '16:9'])).max(4).optional(), language: z.string().optional(), watermark_enabled: z.boolean().optional() }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ video_id, ...rest }) => call(token, 'POST', `/videos/${video_id}/exports`, rest, 'export_video'),
  )
  server.registerTool(
    'list_exports',
    {
      title: 'List exports',
      description: 'Every export of a video, newest first, with status and download links for completed ones. Older exports do not contain newer edits.',
      inputSchema: z.object({ video_id: z.number().int() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id }) => call(token, 'GET', `/videos/${video_id}/exports`, undefined, 'list_exports'),
  )
  server.registerTool('estimate_retry', {
    title: 'Quote retrying a failed video',
    description: 'Get a new authorized ceiling for retrying failed composable generation. Resolve any prior uncertain operation first. Show this quote to the user before retry_video.',
    inputSchema: z.object({ video_id: z.number().int() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: false, openWorldHint: false },
  }, async ({ video_id }) => call(token, 'POST', `/videos/${video_id}/retry-quotes`, {}, 'estimate_retry'))
  server.registerTool('cancel_operation', {
    title: 'Cancel remaining operation work',
    description: 'Only after the user agrees: fence out remaining work and release its unused reservation. Completed charges remain. Refuses while a worker/request is active; inspect get_operation first.',
    inputSchema: z.object({ quote_id: z.string().max(32), confirm: z.literal(true) }),
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false },
  }, async ({ quote_id, confirm }) => call(token, 'POST', `/operations/${encodeURIComponent(quote_id)}/cancel`, { confirm }, 'cancel_operation'))
  server.registerTool(
    'retry_video',
    {
      title: 'Retry a failed video',
      description: 'Retry generation of a failed video, or resume the failed parts of one. Requires an estimate_retry quote and user approval. Uses the original idempotency key on transport retries.',
      inputSchema: z.object({ video_id: z.number().int(), quote_id: z.string(), idempotency_key: z.string().optional() }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id, quote_id, idempotency_key }) => call(token, 'POST', `/videos/${video_id}/retry`, { quote_id, idempotency_key: idempotency_key || quote_id }, 'retry_video'),
  )

  // ── WyvStudio's own in-app assistant as a bounded planner.
  server.registerTool(
    'ask_wyvstudio_assistant',
    {
      title: 'Ask WyvStudio\'s assistant to plan an edit',
      description: 'For broad or vague edit requests ("make this more energetic", "tighten the middle", "give it a warmer voice"), hand the request to WyvStudio\'s in-app assistant. It knows the editor\'s tools and returns a plan: concrete actions with what each changes and its credits, plus a plan_id (10 minutes). Nothing is applied. Show the user the actions and total, then apply_assistant_plan if they agree. For precise, known changes prefer propose_edits.',
      inputSchema: z.object({
        video_id: z.number().int(),
        request: z.string().min(2).max(1000).describe('The user\'s request, in their words.'),
        scene_id: z.number().int().optional().describe('Limit the plan to one scene.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ video_id, ...rest }) => call(token, 'POST', `/videos/${video_id}/assistant/plans`, rest, 'ask_wyvstudio_assistant'),
  )
  server.registerTool('prepare_delivery', {
    title: 'Check a video before app delivery',
    description: 'Preflight public sharing, an approval request or scheduling in the app (publish_video posts directly; use this for the in-app scheduler or approvals). Requires the current project revision and explicit completed export id. Returns an authenticated editor link and confirmation checklist only. DOES NOT publish, send mail, create a public link or schedule a post. The user must review the export and confirm recipient/destination in the app. The app does not automatically select the supplied export. Export/download support is not publishing support.',
    inputSchema: z.object({ video_id: z.number().int(), action: z.enum(['public_share', 'approval_request', 'schedule']), revision: z.string(), export_id: z.number().int().positive(), allow_stale: z.boolean().optional().describe('True only after the user explicitly agrees to use this older export.') }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ video_id, ...args }) => call(token, 'POST', `/videos/${video_id}/delivery/handoff`, args, 'prepare_delivery'))

  server.registerTool('get_scene_preview', {
    title: 'Show a scene\'s visual or animation',
    description: 'A JPEG preview of one scene: its still or stock visual, or a frame of its animation (default: the animation when one exists). Show it to the user inline so they can judge the scene without opening the app. Spends nothing. The result carries the image and a preview_url (a JPEG link valid for 12 hours) for clients that show pictures by URL.',
    inputSchema: z.object({ video_id: z.number().int(), scene_id: z.number().int(), kind: z.enum(['visual', 'animation']).optional() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ video_id, scene_id, kind }) => preview(token, `/videos/${video_id}/scenes/${scene_id}/preview${kind ? `?kind=${kind}` : ''}`, 'get_scene_preview', 'Preview of the scene as it is now; the rendered video may differ in framing and captions.'))

  server.registerTool('get_character_preview', {
    title: 'Show a character',
    description: 'A JPEG preview of a character: its reference photo, or its latest generated image when it has no photo. Show it inline. Spends nothing. The result carries the image and a preview_url (a JPEG link valid for 12 hours) for clients that show pictures by URL.',
    inputSchema: z.object({ character_id: z.number().int() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ character_id }) => preview(token, `/characters/${character_id}/preview`, 'get_character_preview', 'The character as WyvStudio will match it.'))

  server.registerTool('get_asset_preview', {
    title: 'Show a library image or video',
    description: 'A JPEG preview of any image or video asset in the library or on a generation result (a frame, for video). Show it inline. Spends nothing. The result carries the image and a preview_url (a JPEG link valid for 12 hours) for clients that show pictures by URL.',
    inputSchema: z.object({ asset_id: z.number().int() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ asset_id }) => preview(token, `/assets/${asset_id}/preview`, 'get_asset_preview', 'Downsized preview; the original is the asset itself.'))

  server.registerTool('share_video', {
    title: 'Turn the public watch link on or off',
    description: 'Gives the user a public link (no login) to watch the video\'s latest completed export, or turns that link off. Reversible; spends no credits. Needs a completed export first. Tell the user anyone with the link can watch.',
    inputSchema: z.object({ video_id: z.number().int(), enabled: z.boolean().optional().describe('Default true; false turns the link off.') }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true },
  }, async ({ video_id, enabled }) => call(token, 'POST', `/videos/${video_id}/share`, enabled === undefined ? {} : { enabled }, 'share_video'))

  server.registerTool('list_social_accounts', {
    title: 'List connected social accounts',
    description: 'The YouTube, TikTok, Instagram and Facebook accounts connected to this workspace, with ids for publish_video, and whether this plan can publish. Accounts are connected in the app.',
    inputSchema: z.object({}),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async () => call(token, 'GET', '/social-accounts', undefined, 'list_social_accounts'))

  server.registerTool('publish_video', {
    title: 'Publish a finished video to a social account',
    description: 'POSTS TO AN EXTERNAL ACCOUNT and cannot be undone. Posts a completed export now, or schedules it for scheduled_at. Before calling: read the project for its current revision, pick the export id from get_video_result, pick the account from list_social_accounts, and show the user the account, caption, title, visibility and time. Set confirm=true only after the user explicitly approved that exact post. Returns a post id; poll get_post until published (post_url) or failed. Spends no credits.',
    inputSchema: z.object({
      video_id: z.number().int(), revision: z.string(), export_id: z.number().int().positive(), social_account_id: z.number().int().positive(),
      caption: z.string().max(5000).optional(), title: z.string().max(512).optional().describe('YouTube title.'), description: z.string().max(5000).optional(),
      visibility: z.enum(['public', 'unlisted', 'private']).optional(), hashtags: z.array(z.string().max(100)).max(30).optional(),
      scheduled_at: z.string().optional().describe('ISO 8601 with timezone; omit to post now.'),
      confirm: z.boolean().describe('true only after the user approved the account, caption and time.'),
      allow_stale: z.boolean().optional().describe('Post an older export on purpose, after the user agreed.'),
    }),
    annotations: { readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: true },
  }, async ({ video_id, ...args }) => call(token, 'POST', `/videos/${video_id}/posts`, args, 'publish_video'))

  // Undo / redo for Classic videos (2026-10-10): one history per video, shared with the editor and every assistant.
  server.registerTool('get_edit_history', {
    title: 'Edit history of a Classic video',
    description: 'What undo and redo would do next (undo_label, redo_label) and the latest edits, each with who made it (user, assistant, cruise). Classic videos only (numeric video id); a Create video has versions instead. Free.',
    inputSchema: z.object({ video_id: z.number().int() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ video_id }) => call(token, 'GET', `/videos/${video_id}/history`, undefined, 'get_edit_history'))

  server.registerTool('undo_edit', {
    title: 'Undo the latest edit',
    description: "Puts the video back to before its latest edit, whoever made it. Call get_edit_history first and tell the user what will be undone (undo_label); undo only when they want that. Free: credits are not refunded or charged, generated files are kept, so redo_edit brings it back. Refused while something in the video is still generating. The export becomes out of date, so re-export before delivering.",
    inputSchema: z.object({ video_id: z.number().int(), edit_id: z.number().int().optional().describe('The undo_id you showed the user, from get_edit_history: refused if another step is next by now.') }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
  }, async ({ video_id, edit_id }) => call(token, 'POST', `/videos/${video_id}/undo`, edit_id ? { edit_id } : {}, 'undo_edit'))

  server.registerTool('redo_edit', {
    title: 'Redo the last undone edit',
    description: 'Brings back the edit most recently undone (redo_label from get_edit_history). Free. Not available after a new edit was made since the undo.',
    inputSchema: z.object({ video_id: z.number().int(), edit_id: z.number().int().optional().describe('The redo_id you showed the user, from get_edit_history: refused if another step is next by now.') }),
    annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
  }, async ({ video_id, edit_id }) => call(token, 'POST', `/videos/${video_id}/redo`, edit_id ? { edit_id } : {}, 'redo_edit'))

  server.registerTool('get_post', {
    title: 'Check a published or scheduled post',
    description: 'Status of a post made with publish_video: scheduled, publishing, published (with post_url) or failed. Omit post_id to list the video\'s posts.',
    inputSchema: z.object({ video_id: z.number().int(), post_id: z.number().int().optional() }),
    annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
  }, async ({ video_id, post_id }) => call(token, 'GET', post_id ? `/videos/${video_id}/posts/${post_id}` : `/videos/${video_id}/posts`, undefined, 'get_post'))

  server.registerTool(
    'apply_assistant_plan',
    {
      title: 'Apply an assistant plan',
      description: 'If the result has outcome handoff_required or navigate, show its app link and say confirmation is still required; never report it as scheduled, shared or sent. Run the actions in a plan from ask_wyvstudio_assistant, in order, through WyvStudio\'s assistant. SPENDS CREDITS up to the plan\'s total. Refuses with revision_conflict if the project changed. Use "only" to apply a subset by index. Only after the user agreed.',
      inputSchema: z.object({ video_id: z.number().int(), plan_id: z.string(), only: z.array(z.number().int()).optional(), idempotency_key: z.string().max(128).optional() }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id, plan_id, only, idempotency_key }) => call(token, 'POST', `/videos/${video_id}/assistant/plans/${plan_id}/apply`, { ...(only ? { only } : {}), idempotency_key: idempotency_key || plan_id }, 'apply_assistant_plan'),
  )

  server.registerTool(
    'get_operation',
    {
      title: 'Check an API operation after a timeout',
      description: 'Read execution progress, known results and accounting state by the original quote or plan id. Safe after a timeout. This does not restart work or release credits. needs_attention means investigate; do not create replacement paid work. Media readiness is checked separately with video/generation status.',
      inputSchema: z.object({ quote_id: z.string().max(32).describe('Original quote_id, proposal_id or plan_id.') }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ quote_id }) => call(token, 'GET', `/operations/${encodeURIComponent(quote_id)}`, undefined, 'get_operation'),
  )

  server.registerTool(
    'get_video_status',
    {
      title: 'Check a video',
      description: 'Progress of a video: status is generating, exporting, completed, needs_export or failed, with the current stage, credits spent so far and a project_url the user can open in WyvStudio. When completed, call get_video_result for the file. When failed, read failure.message; retryable means the user can retry from the dashboard.',
      inputSchema: z.object({ video_id: z.number().int().describe('From create_video.') }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id }) => call(token, 'GET', `/videos/${video_id}`, undefined, 'get_video_status'),
  )

  server.registerTool(
    'get_video_result',
    {
      title: 'Get the finished video',
      description: 'The selected completed MP4 as a private, time-limited download link (download_expires_at), plus duration, aspect ratio, credits spent and the project_url. The default selects the newest export, even while pending/failed. Stale or superseded exports need explicit export_id and allow_stale=true after user approval. The link is for the workspace only; nothing is made public.',
      inputSchema: z.object({ video_id: z.number().int(), export_id: z.number().int().optional(), allow_stale: z.boolean().optional().describe('Only true after user agrees to this specific older export.') }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ video_id, export_id, allow_stale }) => {
      const started = Date.now()
      const query = new URLSearchParams()
      if (export_id !== undefined) query.set('export_id', String(export_id))
      if (allow_stale !== undefined) query.set('allow_stale', allow_stale ? '1' : '0')
      const { status, json } = await api(token, 'GET', `/videos/${video_id}/result${query.size ? `?${query}` : ''}`)
      logCall(token, 'get_video_result', status, Date.now() - started, status >= 300 ? json?.error?.code : undefined)
      if (status !== 200) return fail(status, json)
      const v = json.data.video
      return ok(json.data, [{
        type: 'resource_link',
        uri: v.download_url,
        name: v.file_name || 'video.mp4',
        mimeType: 'video/mp4',
        description: `Finished video (${v.aspect_ratio}, ${v.duration_seconds ?? '?'}s). Link expires ${v.download_expires_at}.`,
      }])
    },
  )

  // ── Weave (Create): describe a video, see the plan, approve the price, get it made (L3, 2026-10-09) ──────────
  // The same steps as the app's Weave: a brief starts planning, the plan comes back to show the user, the price is
  // always shown and approved by the user before anything is made, and changes re-plan. Planning itself costs a few
  // credits; making the video costs the approved quote at most.
  const WEAVE_FORMATS = ['offer_ad', 'launch_promo', 'testimonial', 'explainer', 'listicle', 'product_demo', 'ugc_ad', 'before_after', 'tutorial', 'brand_story']
  // Every built-in style in api/resources/create/styles (a test keeps the two lists the same).
  const WEAVE_STYLES = ['collage-zine', 'comic-book', 'data-story', 'editorial-frame', 'glassmorphism', 'isometric', 'kinetic-type', 'launch-reel', 'mascot-explainer', 'neo-brutalism', 'product-ui', 'whiteboard']
  const weaveId = z.string().uuid().describe('The id of the planned video, from when it was planned or from the list of planned videos.')

  server.registerTool(
    'weave_start',
    {
      title: 'Make a video (Create, the default)',
      description: "The default way to make any video, including UGC-style ads. Describe a short branded video and WyvStudio's Creative Director plans it: concept, scenes, script and voice, in the workspace's brand. Planning starts at once and costs a few credits; nothing else is charged until the user approves a price with weave_approve. Write the brief in the user's words, with the product, offer, audience and any exact lines. Then poll weave_status (planning takes a minute or two). Files: upload with upload_asset and pass their ids. A TikTok, Reel, YouTube or X link in reference_url makes the video in that clip's style; a product page link gives facts and look.",
      inputSchema: z.object({
        brief: z.string().min(3).max(10000).describe("What the video is, in the user's words."),
        format: z.enum(WEAVE_FORMATS).optional().describe('The kind of video, when the user chose one: offer_ad (product ad), launch_promo (launch teaser), testimonial (spoken to camera), explainer, listicle (tips), product_demo, ugc_ad, before_after, tutorial, brand_story. Leave out to let the Creative Director choose.'),
        aspect_ratio: z.enum(['9:16', '16:9', '1:1', '4:5']).optional().describe('9:16 for Reels, TikTok and Shorts (the default).'),
        duration_seconds: z.number().int().min(5).max(30).optional().describe('Length in seconds; 15 by default.'),
        voice: z.string().max(40).optional().describe('A narration voice name (for example Kore, Puck, Charon, Erinome) or "clone" for the workspace\'s own cloned voice. Leave out to let the Creative Director choose.'),
        style_pack: z.enum(WEAVE_STYLES).optional().describe('A WyvStudio look to follow. Leave out to let the Creative Director choose from the brand.'),
        effort: z.enum(['quick', 'standard', 'thorough']).optional().describe('How much care goes into the build; standard by default.'),
        captions: z.boolean().optional().describe('Spoken words on screen; true by default.'),
        reference_url: z.string().url().max(500).optional().describe('A video post to match the style of, or a page with facts about the product.'),
        reference_match: z.enum(['exact', 'similar', 'inspired']).optional().describe('How closely to follow a reference video (reference_url or an attached clip): exact (moment for moment, with the user\'s product and words), similar (its format, look and pacing, the user\'s own story) or inspired (just the idea). Leave out and the Creative Director asks the user.'),
        asset_ids: z.array(z.number().int().min(1)).max(10).optional().describe('Library asset ids (from upload_asset or list_library): logos, product photos, clips.'),
        idempotency_key: z.string().max(100).optional().describe('Repeat the same key to retry safely without starting a second video.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: true },
    },
    async (input) => call(token, 'POST', '/weave/videos', input, 'weave_start'),
  )

  server.registerTool(
    'weave_templates',
    {
      title: 'Browse video templates',
      description: "Finished videos the user can start from: each with its kind (offer ad, app showcase, explainer, UGC ad, announcement, from your footage), shape, length, what it asks for and a watch_url to show the user. Start one with weave_from_template. in_plan false means the user's plan does not include that template. follow_options lists how closely a template can be followed.",
      inputSchema: z.object({
        category: z.enum(['offer', 'app', 'explainer', 'ugc', 'announce', 'footage']).optional().describe('Only this kind.'),
        shape: z.enum(['9:16', '16:9', '1:1']).optional().describe('Only this shape.'),
      }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ category, shape }) => {
      const query = new URLSearchParams(Object.entries({ category, shape }).filter(([, v]) => v))
      return call(token, 'GET', `/weave/templates${query.size ? `?${query}` : ''}`, undefined, 'weave_templates')
    },
  )

  server.registerTool(
    'weave_from_template',
    {
      title: 'Make a video from a template',
      description: "Starts planning a video from a template (weave_templates) for the user's product: what it is in their words, with any offer (a link is kept as text, not opened), how closely to follow the template (exact: the same video with their product, words, colours and photos; similar: its format, look and pacing, their own story; inspired: just the idea), the shape, and their photos (upload with upload_asset first). Planning starts at once and uses a few credits. Then weave_status, and weave_approve with the user's yes, as for weave_start.",
      inputSchema: z.object({
        template_id: z.string().regex(/^[A-Za-z0-9-]{1,40}$/).describe('The template id from the list of templates.'),
        product: z.string().min(3).max(2000).describe("The user's product in their words: what it is, plus any offer. A link is kept as text, not opened."),
        match: z.enum(['exact', 'similar', 'inspired']).optional().describe('How closely to follow the template; exact by default.'),
        aspect_ratio: z.enum(['9:16', '16:9', '1:1', '4:5']).optional().describe("The template's own shape by default."),
        asset_ids: z.array(z.number().int().min(1)).max(6).optional().describe('Library asset ids of the product photos or logo to use.'),
        idempotency_key: z.string().max(100).optional().describe('Repeat the same key to retry safely without starting a second video.'),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ template_id, ...body }) => call(token, 'POST', `/weave/templates/${encodeURIComponent(template_id)}/videos`, body, 'weave_from_template'),
  )

  server.registerTool(
    'weave_status',
    {
      title: 'Create video status',
      description: "Where a Create video stands, with what to do next. state is one of: planning (check again shortly), question (the Creative Director asks the user something: ask them and send the answer with weave_reply), plan_ready (show the user the plan; get the price with weave_approve), look_ready (show the user the images; approve them with weave_approve and look_token), building (check again in a minute or two), ready (preview_url to watch; preview links last about 45 minutes, so call again for a fresh one), needs_attention (what went wrong and how to continue). app_url opens it in WyvStudio.",
      inputSchema: z.object({ id: weaveId }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ id }) => call(token, 'GET', `/weave/videos/${encodeURIComponent(id)}`, undefined, 'weave_status'),
  )

  server.registerTool(
    'weave_reply',
    {
      title: 'Reply to the Creative Director or ask for a change',
      description: "Send the user's answer to the Creative Director's question, a change to the plan before it is made, or a change to the finished video (\"make the logo bigger\", \"use a calmer voice\"). The Creative Director re-plans, which costs a few credits; the change itself is priced and approved with weave_approve like the first version. Then poll weave_status.",
      inputSchema: z.object({ id: weaveId, message: z.string().min(1).max(10000).describe("The user's answer or change, in their words."), idempotency_key: z.string().max(100).optional() }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ id, ...body }) => call(token, 'POST', `/weave/videos/${encodeURIComponent(id)}/messages`, body, 'weave_reply'),
  )

  server.registerTool(
    'weave_approve',
    {
      title: 'Price and approve a Create video',
      description: "Two steps, always. 1) Without quote_id: returns the price of what the plan will make (credits_max is the most it can cost; only what is used is charged), what it makes, and a quote_id. Nothing is charged. Show the user the price and wait for their explicit yes. 2) Only after the user agrees: call again with that quote_id to start the build, then poll weave_status. Never pass a quote_id the user has not approved. Approving also agrees to send the brief and approved media to WyvStudio's AI providers. When status is look_ready and the user likes the images, pass look_token in step 1.",
      inputSchema: z.object({
        id: weaveId,
        quote_id: z.string().max(32).optional().describe('Only after the user approved this exact price.'),
        look_token: z.string().regex(/^[a-f0-9]{64}$/).optional().describe('From the plan status when its state is look_ready and the user approved the images.'),
        idempotency_key: z.string().max(100).optional(),
      }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false },
    },
    async ({ id, quote_id, look_token, idempotency_key }) => quote_id
      ? call(token, 'POST', `/weave/videos/${encodeURIComponent(id)}/runs`, { quote_id, ...(idempotency_key ? { idempotency_key } : {}) }, 'weave_approve')
      : call(token, 'POST', `/weave/videos/${encodeURIComponent(id)}/quotes`, look_token ? { look_token } : {}, 'weave_approve'),
  )

  server.registerTool(
    'weave_list',
    {
      title: 'List Create videos',
      description: "The workspace's newest Create videos with each one's state, newest first. Use an id with weave_status, weave_reply or weave_share.",
      inputSchema: z.object({ limit: z.number().int().min(1).max(50).optional() }),
      annotations: { readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false },
    },
    async ({ limit }) => call(token, 'GET', `/weave/videos${limit ? `?limit=${limit}` : ''}`, undefined, 'weave_list'),
  )

  server.registerTool(
    'weave_share',
    {
      title: 'Share a Create video',
      description: 'A link anyone can watch the finished video at (saved to the library first). Pass version for an earlier one; enabled false turns the link off.',
      inputSchema: z.object({ id: weaveId, version: z.number().int().min(1).optional(), enabled: z.boolean().optional() }),
      annotations: { readOnlyHint: false, destructiveHint: false, idempotentHint: true, openWorldHint: true },
    },
    async ({ id, ...body }) => call(token, 'POST', `/weave/videos/${encodeURIComponent(id)}/share`, body, 'weave_share'),
  )

  return server
}

const handlerFor = (profile) => createMcpHandler((ctx) => {
  const token = ctx.authInfo?.token
  if (!token) throw new OAuthError(OAuthErrorCode.InvalidToken, 'Missing bearer token.')
  return buildServer(token, profile)
})
const handler = handlerFor('full')
const appHandler = handlerFor('app')

// ── HTTP ───────────────────────────────────────────────────────────────────

// createMcpExpressApp already parses JSON bodies and validates Host/Origin.
const app = createMcpExpressApp({ host: '0.0.0.0', allowedHosts: ALLOWED_HOSTS, jsonLimit: '12mb' })
const node = toNodeHandler(handler)
const appNode = toNodeHandler(appHandler)
const APP_PUBLIC_URL = MCP_PUBLIC_URL ? MCP_PUBLIC_URL.replace(/\/$/, '') + '/app' : ''

const oauth = Boolean(OAUTH_ISSUER && MCP_PUBLIC_URL)
if (oauth) {
  // Mirrors Laravel's /.well-known/oauth-authorization-server so a connector
  // that lands here first still finds the same endpoints.
  const oauthMetadata = {
    issuer: OAUTH_ISSUER,
    authorization_endpoint: `${OAUTH_ISSUER}/oauth/authorize`,
    token_endpoint: `${OAUTH_ISSUER}/api/v1/oauth/token`,
    registration_endpoint: `${OAUTH_ISSUER}/api/v1/oauth/register`,
    revocation_endpoint: `${OAUTH_ISSUER}/api/v1/oauth/revoke`,
    response_types_supported: ['code'],
    response_modes_supported: ['query'],
    grant_types_supported: ['authorization_code', 'refresh_token'],
    code_challenge_methods_supported: ['S256'],
    token_endpoint_auth_methods_supported: ['none'],
    scopes_supported: ['videos'],
  }
  for (const url of [MCP_PUBLIC_URL, APP_PUBLIC_URL]) app.use(mcpAuthMetadataRouter({
    oauthMetadata,
    resourceServerUrl: new URL(url),
    scopesSupported: ['videos'],
    resourceName: 'WyvStudio',
    dangerouslyAllowInsecureIssuerUrl: OAUTH_ISSUER.startsWith('http://'),
  }))
}
const auth = requireBearerAuth({
  verifier,
  ...(oauth ? { resourceMetadataUrl: getOAuthProtectedResourceMetadataUrl(new URL(MCP_PUBLIC_URL)) } : {}),
})
const appAuth = requireBearerAuth({
  verifier,
  ...(oauth ? { resourceMetadataUrl: getOAuthProtectedResourceMetadataUrl(new URL(APP_PUBLIC_URL)) } : {}),
})

app.get('/healthz', (_req, res) => res.json({ ok: true, api: API_BASE_URL }))
const logConnect = (req, endpoint) => {
  const method = req.body?.method
  if (method && !String(method).startsWith('notifications/') && method !== 'tools/call') {
    const token = req.headers.authorization?.replace(/^Bearer\s+/i, '') || ''
    const caller = token ? createHash('sha256').update(token).digest('hex').slice(0, 12) : 'anon'
    console.log(JSON.stringify({ ts: new Date().toISOString(), rpc: method, endpoint, caller, kind: token.startsWith('wyv_oat_') ? 'oauth' : 'key' }))
  }
}
app.all('/mcp/app', appAuth, (req, res) => { logConnect(req, 'app'); void appNode(req, res, req.body) })
app.all('/mcp', auth, (req, res) => {
  // The handshake and listing are not tool calls, so logCall never sees
  // them; one line here shows what a client did on connect (initialize,
  // tools/list) and which caller it was.
  const method = req.body?.method
  if (method && !String(method).startsWith('notifications/') && method !== 'tools/call') {
    const token = req.headers.authorization?.replace(/^Bearer\s+/i, '') || ''
    const caller = token ? createHash('sha256').update(token).digest('hex').slice(0, 12) : 'anon'
    console.log(JSON.stringify({ ts: new Date().toISOString(), rpc: method, caller, kind: token.startsWith('wyv_oat_') ? 'oauth' : 'key' }))
  }
  void node(req, res, req.body)
})

app.listen(PORT, '0.0.0.0', () => {
  console.log(`wyvstudio mcp ${VERSION} listening on :${PORT}, api ${API_BASE_URL}, hosts ${ALLOWED_HOSTS.join(',')}, oauth ${oauth ? OAUTH_ISSUER : 'off'}`)
})
