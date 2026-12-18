<script setup>
import { looksLikeScript, spokenSeconds } from '../utils/scriptText.js'
import { computed, ref, watch, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import api from '../services/api'
import { LANGUAGES, languageLabel } from '../composables/languages'
import { apiErrorMessage } from '../composables/apiError'

const props = defineProps({
  channels: { type: Array, default: () => [] },
})

const emit = defineEmits(['created'])

const router = useRouter()

const show = ref(false)

// 0 = path picker (Start from Scratch vs Generate from brief — new step
//     that fronts the wizard so blank-project users don't slog through niche
//     selection)
// 1 = niche pick (only in Generate path)
// 2 = source type
// 3 = content (or, in the blank path, the minimal title/aspect/channel form)
const wizardStep = ref(0)
const niches = ref([])
const selectedNicheId = ref(null)
const customNicheSelected = ref(false)
const customNicheName = ref('')
const customNicheContext = ref('')
const customNicheVisualStyle = ref('')
const customNicheVoiceTone = ref('')
const customNicheMusicMood = ref('')
const wizardSourceType = ref('prompt')
const wizardCreateState = ref('idle')
const wizardCreateError = ref('')
const languageSelections = ref(['en'])
// The one-shot path never carried a language: a prompt always produced an
// English script and an English voiceover whatever was picked elsewhere.
// null = detect it from the prompt (fix A4, 2026-10-28): a default of 'en' was always sent, so the server's detection
// never ran and a Spanish prompt made an English video.
const oneShotLanguage = ref(null)
const oneShotLangOpen = ref(false)
const platformTarget = ref('tiktok')
const aspectRatio = ref('9:16')
const channelId = ref('')

// Proportional rectangle for an aspect ratio, centered in an 18×18 viewBox —
// lets the picker show what each screen shape looks like, not just the label.
function aspectIcon(ratio) {
  const [rw, rh] = String(ratio || '9:16').split(':').map(Number)
  const box = 15
  const scale = box / Math.max(rw || 9, rh || 16)
  const w = (rw || 9) * scale
  const h = (rh || 16) * scale
  return { w, h, x: (18 - w) / 2, y: (18 - h) / 2 }
}
const brandKitId = ref('')
const title = ref('')
const durationTargetSeconds = ref('60')
// A finished script pasted as an idea, and a length the text cannot fill (2026-10-12, workspace 45): said before anything is made.
const promptIsScript = computed(() => wizardSourceType.value === 'prompt' && looksLikeScript(promptText.value))
function usePromptAsScript() {
  scriptText.value = promptText.value
  allowScriptEdit.value = false
  setWizardSourceType('script')
}
const lengthNote = computed(() => {
  const text = wizardSourceType.value === 'script' ? scriptText.value : (promptIsScript.value ? promptText.value : '')
  if (!text.trim()) return ''
  const runs = spokenSeconds(text)
  const chosen = Number(durationTargetSeconds.value || 60)
  if (Math.abs(runs - chosen) < Math.max(15, chosen * 0.35)) return ''
  return `Your text runs about ${runs} seconds spoken; you chose ${chosen}. ` + (wizardSourceType.value === 'script'
    ? 'Your words are kept as written, so the video follows their length.'
    : runs < chosen ? 'To fill the rest the script would need more than your text says: use it as written, or pick a shorter length.' : 'It will be shortened to fit: pick a longer length to keep it all.')
})
const contentGoal = ref('')
const promptText = ref('')
const scriptText = ref('')
const allowScriptEdit = ref(false) // off by default → pasted script kept verbatim
const urlText = ref('')
const csvText = ref('')
const productName = ref('')
const productDescription = ref('')
const productUrl = ref('')
const targetAudience = ref('')
const audioFile = ref(null)
const videoFile = ref(null)
const pdfFile = ref(null)
// Dry-run result for the uploaded PDF. Free and side-effect-free: the service
// analyses without rendering, so the user sees what reading the scanned pages
// would cost BEFORE any credits move.
const pdfAnalysis = ref(null)
const pdfAnalysing = ref(false)
const pdfReadScanned = ref(false)   // radio: read scanned pages, or skip them
const imageFiles = ref([])
const imagePreviewItems = ref([])
const imageContext = ref('')
const sourceImageAssetIds = ref([])
const imageVisualMode = ref('upload')
const aiBrollStyle = ref('photorealistic')
// Free-text descriptor used when the user picks the 'custom' chip. Sent to
// the backend as project.custom_visual_style and is substituted into every
// scene's image prompt in place of a preset style descriptor.
const customVisualStyle = ref('')
// Defaults to AI visuals, not stock. Stock was the silent default and it is
// the weakest output the product makes — a CREATOR-tier customer refunded
// after one 8-scene video came out as stock clips with a voiceover, comparing
// it to HeyGen. Stock stays available, but as a deliberate choice.
const globalVisualMode = ref('ai_images') // 'stock_video' | 'stock_images' | 'ai_images' | 'ai_video' | 'waveform'

// ── AI Video (animated b-roll) ─────────────────────────────────────────
// The video model is the real price lever — a 4x spread per scene — so it is
// an explicit choice, never a hidden default.
const animateTier = ref('quick')
const animationPacing = ref('short')

// ── Audiogram (waveform) look, pickable at creation ────────────────────
// Same catalogs as the editor's audiogram panel; the choice lands in
// waveform_settings_json, which BreakdownScenesJob copies onto every scene.
const audiogramStyle = ref('bars')
const audiogramColor = ref('#ff6b35')
const audiogramBg = ref('dark')
const AUDIOGRAM_STYLES = [
  { key: 'bars',    label: 'Classic' },
  { key: 'mirror',  label: 'Mirror'  },
  { key: 'circle',  label: 'Radial'  },
  { key: 'minimal', label: 'Minimal' },
]
const AUDIOGRAM_COLORS = ['#ff6b35', '#60a5fa', '#34d399', '#a78bfa', '#f472b6', '#fbbf24', '#ffffff']
const AUDIOGRAM_BACKGROUNDS = [
  { key: 'dark',   label: 'Dark',   css: 'linear-gradient(180deg,#0d0d1a 0%,#0a0a14 100%)' },
  { key: 'black',  label: 'Black',  css: '#000' },
  { key: 'purple', label: 'Purple', css: 'linear-gradient(135deg,#1a0a2e 0%,#0d0d2b 50%,#14102a 100%)' },
  { key: 'ocean',  label: 'Ocean',  css: 'linear-gradient(135deg,#0a1628 0%,#0d1f3c 50%,#0a0e1a 100%)' },
]
const audiogramBgStyle = computed(() => {
  const bg = AUDIOGRAM_BACKGROUNDS.find(b => b.key === audiogramBg.value)
  return { background: bg ? bg.css : AUDIOGRAM_BACKGROUNDS[0].css }
})
const ANIMATE_TIER_OPTIONS = [
  { key: 'seedance_lite', label: 'Seedance Lite', sub: '720p · fastest', cr: 30 },
  { key: 'quick',         label: 'Wan 2.5',       sub: '480p · balanced', cr: 50 },
  { key: 'veo_fast',      label: 'Veo 3.1 Fast',  sub: 'Google · sharp motion', cr: 80 },
  { key: 'premium',       label: 'Kling Pro',     sub: 'pro mode · cinematic', cr: 100 },
  { key: 'happywan',      label: 'HappyWan',      sub: 'Alibaba · 720p · sound', cr: 102 },
  { key: 'seedance_25',   label: 'Seedance 2.5',  sub: 'ByteDance flagship', cr: 105 },
  { key: 'seedance_pro',  label: 'Seedance Pro',  sub: '1080p · sharpest', cr: 125 },
]

// Server-priced quote for AI Video. Local arithmetic is NOT trusted for this
// mode — per-scene cost is image + animation and scene count follows the
// animated pacing rule, both of which live in the backend. Quote = charge.
const aiVideoEstimates = ref({})
const aiVideoEstimate = computed(() => aiVideoEstimates.value[animationPacing.value] ?? null)
const aiVideoEstimateLoading = ref(false)
let aiVideoEstimateTimer = null
let aiVideoEstimateRequest = 0
async function refreshAiVideoEstimate() {
  if (globalVisualMode.value !== 'ai_video') return
  const requestId = ++aiVideoEstimateRequest
  aiVideoEstimateLoading.value = true
  const payload = {
    source_type: wizardSourceType.value || 'prompt',
    source_content_raw: (wizardSourceType.value === 'prompt' ? promptText.value : '') || null,
    visual_generation_mode: 'ai_video',
    duration_target_seconds: Number(durationTargetSeconds.value || 60),
    animate_tier: animateTier.value,
    ...estimateExtras(),
  }
  try {
    const choices = await Promise.all(['short', 'long'].map(async pacing => {
      const res = await api.post('/projects/estimate-credits', { ...payload, animation_pacing: pacing })
      return [pacing, res?.data?.data]
    }))
    if (requestId === aiVideoEstimateRequest) aiVideoEstimates.value = Object.fromEntries(choices)
  } catch {
    if (requestId === aiVideoEstimateRequest) aiVideoEstimates.value = {}
  } finally {
    if (requestId === aiVideoEstimateRequest) aiVideoEstimateLoading.value = false
  }
}
watch([globalVisualMode, animateTier, durationTargetSeconds], () => {
  ++aiVideoEstimateRequest
  aiVideoEstimates.value = {}
  clearTimeout(aiVideoEstimateTimer)
  aiVideoEstimateLoading.value = globalVisualMode.value === 'ai_video'
  if (globalVisualMode.value === 'ai_video') aiVideoEstimateTimer = setTimeout(refreshAiVideoEstimate, 250)
}, { flush: 'sync' })
// Every other visual mode is priced by the server too (fix A1, 2026-10-28): the browser's own sum used 15 credits an
// image and counted scenes from the prompt's words, so a 60 s AI-image video showed 144-212 credits and cost about 552.
const serverEstimate = ref(null)
let serverEstimateTimer = null
let serverEstimateRequest = 0
function estimateExtras() {
  return {
    ...(selectedWizardVoiceKey.value ? { voice_id: selectedWizardVoiceKey.value } : {}),
    ...(selectedCharacterId.value ? { character_id: Number(selectedCharacterId.value) } : {}),
    // The niche's pace changes how many scenes are made, so the price follows it.
    ...(selectedNicheId.value ? { niche_id: Number(selectedNicheId.value) } : {}),
  }
}
async function refreshServerEstimate() {
  const mode = globalVisualMode.value
  if (mode === 'ai_video' || wizardSourceType.value === 'blank') { serverEstimate.value = null; return }
  const requestId = ++serverEstimateRequest
  const content = wizardSourceType.value === 'prompt' ? promptText.value
    : wizardSourceType.value === 'script' ? scriptText.value
    : wizardSourceType.value === 'product_description' ? productDescription.value
    : wizardSourceType.value === 'csv_topic' ? [csvBatch.value.header, csvBatch.value.rows[0] || ''].filter(Boolean).join('\n') : ''
  try {
    const res = await api.post('/projects/estimate-credits', {
      source_type: wizardSourceType.value || 'prompt',
      source_content_raw: (content || '').slice(0, 10000) || null,
      visual_generation_mode: mode,
      duration_target_seconds: Number(durationTargetSeconds.value || 60),
      ...estimateExtras(),
    })
    if (requestId === serverEstimateRequest) serverEstimate.value = res?.data?.data ?? null
  } catch {
    if (requestId === serverEstimateRequest) serverEstimate.value = null
  }
}
function scheduleServerEstimate() {
  clearTimeout(serverEstimateTimer)
  serverEstimateTimer = setTimeout(refreshServerEstimate, 300)
}
const brandKits = ref([])
// Voice picker — selected at wizard time, applied to every generated scene
// as default_voice_settings_json.voice_id. Loaded from /voice-profiles on
// mount; falls back to a hardcoded shortlist if the call fails.
const wizardVoices = ref([])
const selectedWizardVoiceKey = ref('alloy')
// A niche or channel picks the narrator and the style until the user chooses their own (2026-10-28): the voice was the
// first in an alphabetical list and the style always photorealistic, whatever the niche.
const voiceTouched = ref(false)
// Stop after the script to read and approve it before pictures and voice are paid for (2026-10-28).
const reviewScript = ref(false)
const styleTouched = ref(false)
const wizardVoicePrompt = ref('')
const voicePickerOpen = ref(false)
const characterPickerOpen = ref(false)
async function loadWizardVoices() {
  try {
    const res = await api.get('/voice-profiles')
    // Endpoint returns { data: { voice_profiles: [...] } } — NOT a bare array.
    // Earlier I was reading res.data.data which gave back the wrapper object,
    // so wizardVoices stayed [] and the trigger showed the 'Default' fallback.
    const list = Array.isArray(res?.data?.data?.voice_profiles)
      ? res.data.data.voice_profiles
      : []
    if (list.length) {
      wizardVoices.value = list
      // Default to whatever was first if nothing matches the current pick.
      if (!list.find((v) => v.provider_voice_key === selectedWizardVoiceKey.value)) {
        selectedWizardVoiceKey.value = list[0].provider_voice_key
      }
    }
  } catch { /* fall back to whatever we had */ }
}
const selectedWizardVoice = computed(
  () => wizardVoices.value.find((v) => v.provider_voice_key === selectedWizardVoiceKey.value) ?? null,
)

// Character (optional) — picked at wizard time, stamped onto every
// scene this project generates. Empty string = "no character".
const characters = ref([])
const selectedCharacterId = ref('')
const selectedCharacter = computed(() => characters.value.find((c) => String(c.id) === String(selectedCharacterId.value)) ?? null)
// The price follows everything it depends on: mode, length, source, its text (debounced), voice engine and character.
watch([globalVisualMode, durationTargetSeconds, wizardSourceType, promptText, scriptText, productDescription, csvText, selectedWizardVoiceKey, selectedCharacterId, selectedNicheId],
  scheduleServerEstimate, { immediate: true })
watch([selectedWizardVoiceKey, selectedCharacterId], () => { if (globalVisualMode.value === 'ai_video') refreshAiVideoEstimate() })

const selectedNiche = computed(() => niches.value.find((n) => n.id === selectedNicheId.value) ?? null)
const openNicheDropdown = ref('') // which custom-niche multi-select dropdown is open: '' | visual | voice | music
// Custom-niche preset chips (multi-select; all optional/blank-able). Selections
// are stored comma-joined in the existing string refs, so the prompt block +
// summary consumers stay unchanged.
const VISUAL_STYLE_OPTS = ['Cinematic', 'Clean', 'Premium', 'Minimalist', 'Documentary', 'Dark & moody', 'Vibrant', 'Retro', 'Luxury', 'Bold', 'Natural']
const VOICE_TONE_OPTS = ['Confident', 'Warm', 'Expert', 'Energetic', 'Calm', 'Authoritative', 'Friendly', 'Dramatic', 'Playful', 'Serious', 'Inspirational', 'Conversational']
const MUSIC_MOOD_OPTS = ['Calm luxury', 'Upbeat', 'Dark', 'Inspiring', 'Chill', 'Dramatic', 'Energetic', 'Ambient', 'Corporate', 'Cinematic', 'Uplifting']
function nicheChipActive(current, label) {
  return String(current || '').split(',').map((s) => s.trim().toLowerCase()).includes(label.toLowerCase())
}
function toggleNicheChip(current, label) {
  const parts = String(current || '').split(',').map((s) => s.trim()).filter(Boolean)
  const i = parts.findIndex((p) => p.toLowerCase() === label.toLowerCase())
  if (i >= 0) parts.splice(i, 1)
  else parts.push(label)
  return parts.join(', ')
}

const customNicheSummary = computed(() => {
  return [
    customNicheName.value.trim(),
    customNicheVisualStyle.value.trim() ? `${customNicheVisualStyle.value.trim()} visuals` : '',
    customNicheVoiceTone.value.trim() ? `${customNicheVoiceTone.value.trim()} voice` : '',
    customNicheMusicMood.value.trim() ? `${customNicheMusicMood.value.trim()} music` : '',
  ].filter(Boolean).join(', ')
})

const sourceOptions = [
  { key: 'prompt',              icon: '✍️', label: 'Write a Prompt',     hint: 'AI generates the script' },
  { key: 'script',              icon: '📄', label: 'Paste a Script',      hint: 'Your script, broken into scenes' },
  { key: 'url',                 icon: '🔗', label: 'From URL / Article',  hint: 'Paste any article link' },
  { key: 'images',              icon: '🖼️', label: 'Upload Images',       hint: 'AI generates matching visuals' },
  { key: 'product_description', icon: '📦', label: 'Product Description', hint: 'Name, features, audience' },
  { key: 'audio_upload',        icon: '🎙️', label: 'Upload Audio',        hint: 'Transcribe and structure' },
  { key: 'video_upload',        icon: '🎬', label: 'Upload Video',        hint: 'Extract and repurpose' },
  { key: 'pdf_upload',          icon: '📄', label: 'Upload PDF',          hint: 'Turn a document into a video' },
  { key: 'csv_topic',           icon: '📋', label: 'CSV Batch',           hint: 'Multiple topics at once' },
  // 'blank' / 'Start from Scratch' used to live here; promoted to the new
  // step-0 path picker so blank users don't have to scroll past 8 other
  // options to find it.
]

const durationOptions = [
  { label: '30s', value: '30' },
  { label: '60s', value: '60' },
  { label: '90s', value: '90' },
  { label: '3 min', value: '180' },
]

// The content step keeps the main choices in view and folds the rest (niche defaults, character, voice, channel,
// language, title) under "More options", summed up in one line so nothing set there is hidden.
const moreOptionsOpen = ref(false)
const moreOptionsSummary = computed(() => [
  `Voice ${selectedWizardVoice.value?.name ?? 'default'}`,
  selectedCharacter.value ? selectedCharacter.value.name : 'No character',
  languageLabel(languageSelections.value[0]) || 'English',
  props.channels.find((ch) => String(ch.id) === String(channelId.value))?.name ?? 'No channel',
].join(' · '))

// AI first — it's the default and the differentiated output. Stock sat at the
// top and was preselected, which is what most projects silently shipped with.
const visualTypeOptions = [
  { key: 'ai_images', label: 'AI Images', hint: 'Generated frames in your chosen style' },
  { key: 'ai_video', label: 'AI Video', hint: 'AI images animated into real motion — premium b-roll' },
  { key: 'stock_video', label: 'Stock Video', hint: 'Real clips matched to each scene' },
  { key: 'stock_images', label: 'Stock Images', hint: 'Editorial stills and image montages' },
  { key: 'waveform', label: 'Audiogram', hint: 'Audio-reactive bars for podcasts and narration' },
]

function projectVisualTypeForMode(mode) {
  if (mode === 'ai_images') return 'ai_image'
  if (mode === 'stock_images') return 'stock_image'
  if (mode === 'waveform') return 'waveform'
  // 'stock_video' — and anything unrecognised, which the API then rejects
  // rather than silently generating something else.
  return 'stock_clip'
}

const aiBrollStyleOptions = [
  { key: 'cinematic',      label: 'Cinematic',      hint: 'Dramatic film-style shots',    tone: 'rgba(251,191,36,0.22)' },
  { key: 'photorealistic', label: 'Photorealistic', hint: 'Cinematic real-world stills',  tone: 'rgba(167,139,250,0.24)' },
  { key: 'realistic',      label: 'Realistic',      hint: 'Natural people and places',    tone: 'rgba(96,165,250,0.2)' },
  { key: '3d_animated',    label: '3D Animated',    hint: 'Pixar-quality 3D renders',     tone: 'rgba(34,211,238,0.22)' },
  { key: 'cyberpunk_80s',  label: '80s Cyberpunk',  hint: 'Neon retro future',            tone: 'rgba(236,72,153,0.22)' },
  { key: 'anime_80s',      label: '80s Anime',      hint: 'Vintage cel animation',        tone: 'rgba(52,211,153,0.18)' },
  { key: 'anime_90s',      label: '90s Anime',      hint: 'Painted anime worlds',         tone: 'rgba(251,191,36,0.2)' },
  { key: 'anime',          label: 'Anime',          hint: 'Vibrant cel-shaded art',       tone: 'rgba(244,114,182,0.22)' },
  { key: 'dark_fantasy',   label: 'Dark Fantasy',   hint: 'Gothic and ethereal',          tone: 'rgba(148,163,184,0.24)' },
  { key: 'fantasy_retro',  label: 'Fantasy Retro',  hint: 'Painterly storybook magic',    tone: 'rgba(129,140,248,0.2)' },
  { key: 'comic',          label: 'Comic',          hint: 'Bold ink and action',          tone: 'rgba(248,113,113,0.22)' },
  { key: 'film_noir',      label: 'Film Noir',      hint: 'Black and white shadows',      tone: 'rgba(255,255,255,0.16)' },
  { key: 'dark',           label: 'Dark',           hint: 'Moody high-contrast noir',     tone: 'rgba(30,30,50,0.8)' },
  { key: 'line_drawing',   label: 'Line Drawing',   hint: 'Clean monochrome sketch',      tone: 'rgba(255,255,255,0.26)' },
  { key: 'watercolor',     label: 'Watercolor',     hint: 'Soft illustrated washes',      tone: 'rgba(45,212,191,0.2)' },
  { key: 'paper_cutout',   label: 'Paper Cutout',   hint: 'Layered paper collage',        tone: 'rgba(251,146,60,0.18)' },
  { key: 'cartoon',        label: 'Cartoon',        hint: 'Simple expressive art',        tone: 'rgba(251,146,60,0.22)' },
  { key: 'documentary',    label: 'Documentary',    hint: 'Natural light realism',        tone: 'rgba(74,222,128,0.18)' },
  { key: 'minimalist',     label: 'Minimalist',     hint: 'Clean muted composition',      tone: 'rgba(148,163,184,0.18)' },
  { key: 'vintage',        label: 'Vintage',        hint: 'Retro film grain aesthetic',   tone: 'rgba(217,119,6,0.22)' },
  { key: 'neon',           label: 'Neon',           hint: 'Glowing cyberpunk night',      tone: 'rgba(139,92,246,0.26)' },
  // "custom" — last chip so it doesn't shift the grid the user has memorised.
  // When picked, a textarea unfolds below the grid for the user to write the
  // style descriptor that gets appended to every scene's image prompt.
  { key: 'custom',         label: '✦ Custom',       hint: 'Write your own style',         tone: 'rgba(255,107,53,0.22)' },
]

// B2-hosted sample thumbnails keyed by style key, fetched from
// /visual-styles on mount. Merged into the static aiBrollStyleOptions
// at render time so each card shows a real preview instead of the
// colored block. Falls back to the static gradient if the call fails
// or a style doesn't yet have a rendered sample.
const styleSampleByKey = ref({})
async function loadStyleSamples() {
  try {
    const res = await api.get('/visual-styles')
    const list = Array.isArray(res?.data?.data) ? res.data.data : []
    const map = {}
    for (const s of list) if (s.key && s.sample_url) map[s.key] = s.sample_url
    styleSampleByKey.value = map
  } catch { /* keep empty — cards fall back to .ai-broll-art tone */ }
}

watch(channelId, (next, prev) => {
  const channel = props.channels.find((c) => String(c.id) === String(next))
  if (!channel) return
  if (!brandKitId.value || String(brandKitId.value) === String(props.channels.find((c) => String(c.id) === String(prev))?.brand_kit_id || '')) {
    brandKitId.value = channel.brand_kit_id ? String(channel.brand_kit_id) : ''
  }
  if (channel.default_language && languageSelections.value.length === 1) {
    languageSelections.value = [channel.default_language]
    oneShotLanguage.value = channel.default_language
  }
  if (Array.isArray(channel.platform_targets) && channel.platform_targets[0]) {
    platformTarget.value = channel.platform_targets[0]
  }
  // The channel's own narrator, unless the user picked one (it was returned and never used).
  if (channel.default_voice_profile_id && !voiceTouched.value) {
    const v = wizardVoices.value.find((x) => String(x.id) === String(channel.default_voice_profile_id))
    if (v) { selectedWizardVoiceKey.value = v.provider_voice_key; wizardVoicePrompt.value = '' }
  }
})

function nicheTagsFor(niche) {
  const tags = []
  if (niche.default_visual_style) tags.push(niche.default_visual_style)
  if (niche.default_voice_tone) tags.push(niche.default_voice_tone)
  if (niche.default_caption_preset_name) tags.push(niche.default_caption_preset_name)
  return tags
}

function selectSeededNiche(nicheId) {
  selectedNicheId.value = nicheId
  customNicheSelected.value = false
  const niche = niches.value.find((n) => String(n.id) === String(nicheId))
  if (niche && !styleTouched.value && aiBrollStyleOptions.some((o) => o.key === niche.default_visual_style)) {
    aiBrollStyle.value = niche.default_visual_style
  }
  if (niche && !voiceTouched.value && niche.default_voice && wizardVoices.value.some((v) => v.provider_voice_key === niche.default_voice)) {
    selectedWizardVoiceKey.value = niche.default_voice
    wizardVoicePrompt.value = niche.default_voice_prompt || ''
  }
  scrollToActions()
}

function selectCustomNiche() {
  selectedNicheId.value = null
  customNicheSelected.value = true
  scrollToActions()
}

// After a niche pick the Continue button is below the fold on small screens.
// Smoothly bring it into view so the user doesn't have to hunt for it.
function scrollToActions() {
  // Defer one frame so the niche-selected styling has rendered first.
  requestAnimationFrame(() => {
    const target = document.querySelector('.wizard-modal-body .modal-actions')
    if (target) {
      target.scrollIntoView({ behavior: 'smooth', block: 'center' })
    }
  })
}

function setWizardSourceType(sourceType) {
  wizardSourceType.value = sourceType
  // Reset to AI, not stock: stock is the weakest output we make and it was
  // being reselected here every time the source type changed, which quietly
  // undid the default.
  globalVisualMode.value = 'ai_images'
  if (sourceType !== 'images') {
    sourceImageAssetIds.value = []
    imageFiles.value = []
    revokeImagePreviewItems()
  }
}

function trimString(value) { return String(value ?? '').trim() }

function customNichePromptBlock() {
  if (!customNicheSelected.value) return ''
  return [
    customNicheName.value.trim() ? `Custom niche: ${customNicheName.value.trim()}` : 'Custom niche selected',
    customNicheContext.value.trim() ? `Custom niche context: ${customNicheContext.value.trim()}` : '',
    customNicheVisualStyle.value.trim() ? `Preferred visual style: ${customNicheVisualStyle.value.trim()}` : '',
    customNicheVoiceTone.value.trim() ? `Preferred voice tone: ${customNicheVoiceTone.value.trim()}` : '',
    customNicheMusicMood.value.trim() ? `Preferred music mood: ${customNicheMusicMood.value.trim()}` : '',
  ].filter(Boolean).join('\n')
}

// CSV batch (fix A5, 2026-10-28): "Multiple topics at once" made one video from the first row. Each data row is now
// its own video with the same settings; a header row (one that names "topic") is kept on every row for context.
const CSV_BATCH_MAX = 10
const csvBatch = computed(() => {
  const lines = csvText.value.split(/\r?\n/).map(l => l.trim()).filter(Boolean)
  if (!lines.length) return { header: '', rows: [] }
  const header = /\btopic\b/i.test(lines[0]) ? lines[0] : ''
  return { header, rows: (header ? lines.slice(1) : lines).slice(0, CSV_BATCH_MAX), dropped: Math.max(0, (header ? lines.length - 1 : lines.length) - CSV_BATCH_MAX) }
})
function csvRowTitle(row) {
  const first = (row.match(/^\s*"([^"]*)"|^([^,]*)/) || [])
  return (first[1] ?? first[2] ?? '').trim().slice(0, 120)
}

function withCustomNicheContext(source) {
  const customBlock = customNichePromptBlock()
  if (!customBlock) return source
  return [customBlock, source].filter((p) => trimString(p) !== '').join('\n\n')
}

function buildSourceContentRaw(sourceType = wizardSourceType.value) {
  if (sourceType === 'script') return withCustomNicheContext(scriptText.value.trim())
  if (sourceType === 'url') return withCustomNicheContext(urlText.value.trim())
  if (sourceType === 'prompt') return withCustomNicheContext(promptText.value.trim())
  if (sourceType === 'csv_topic') return withCustomNicheContext(csvText.value.trim())
  if (sourceType === 'images') return withCustomNicheContext(imageContext.value.trim())
  // "Start from scratch" is an empty editor: no source text. It used to store the product form's empty labels, which
  // read like a video made from nothing (FIRST-FIX, 2026-10-17).
  if (sourceType === 'blank') return ''
  // The product form needs a name and a line about it, or its link; empty labels alone are not a brief.
  if (!productName.value.trim() && !productDescription.value.trim() && !productUrl.value.trim()) return ''
  return withCustomNicheContext([
    `Product Name: ${productName.value.trim()}`,
    `Product Description: ${productDescription.value.trim()}`,
    productUrl.value.trim() ? `Product URL: ${productUrl.value.trim()}` : '',
    targetAudience.value.trim() ? `Target Audience: ${targetAudience.value.trim()}` : '',
  ].filter(Boolean).join('\n'))
}

function selectedFile(event) { return event.target?.files?.[0] || null }
function selectedFiles(event) { return Array.from(event.target?.files || []).slice(0, 15) }

function revokeImagePreviewItems() {
  imagePreviewItems.value.forEach((item) => URL.revokeObjectURL(item.url))
  imagePreviewItems.value = []
}

function setImageFiles(files) {
  revokeImagePreviewItems()
  imageFiles.value = files.slice(0, 15)
  imagePreviewItems.value = imageFiles.value.map((file) => ({
    key: `${file.name}-${file.size}-${file.lastModified}`,
    name: file.name,
    url: URL.createObjectURL(file),
  }))
}

function appendImageFiles(files) {
  setImageFiles([...imageFiles.value, ...files].slice(0, 15))
}

async function uploadAssetSource(file, assetType) {
  const formData = new FormData()
  formData.append('title', file.name.replace(/\.[^.]+$/, '') || `${assetType} source`)
  formData.append('asset_type', assetType)
  formData.append('description', `Uploaded from the create video ${assetType} source flow.`)
  formData.append('asset_file', file)
  if (channelId.value) formData.append('channel_id', String(channelId.value))
  const res = await api.post('/assets', formData, { headers: { 'Content-Type': 'multipart/form-data' } })
  return res.data?.data?.asset
}

function assetSummary(asset, file) {
  return [
    `asset_id:${asset?.id}`,
    `title:${asset?.title || file.name}`,
    `mime_type:${asset?.mime_type || file.type}`,
    `transcription_status:${asset?.transcription_status || 'queued'}`,
  ].join('\n')
}

async function uploadMediaSource(file, assetType) {
  const asset = await uploadAssetSource(file, assetType)
  return assetSummary(asset, file)
}

async function uploadImageSources() {
  const uploaded = await Promise.all(imageFiles.value.map((f) => uploadAssetSource(f, 'image')))
  sourceImageAssetIds.value = uploaded.map((a) => Number(a?.id)).filter(Boolean)
  return [
    `image_asset_count:${uploaded.length}`,
    ...uploaded.map((a, i) => `Image ${i + 1}\n${assetSummary(a, imageFiles.value[i])}`),
    imageContext.value.trim() ? `context:${imageContext.value.trim()}` : '',
  ].filter(Boolean).join('\n\n')
}

async function resolveSourceContentRaw(sourceType = wizardSourceType.value) {
  if (sourceType === 'audio_upload' && audioFile.value) return uploadMediaSource(audioFile.value, 'audio')
  if (sourceType === 'video_upload' && videoFile.value) return uploadMediaSource(videoFile.value, 'video')
  if (sourceType === 'pdf_upload' && pdfFile.value) {
    if (pdfUploadedRaw.value) return pdfUploadedRaw.value   // uploaded at selection
    const raw = await uploadMediaSource(pdfFile.value, 'document')
    await analysePdf(raw)
    return raw
  }
  if (sourceType === 'images' && imageFiles.value.length > 0) return uploadImageSources()
  return buildSourceContentRaw(sourceType)
}

// The uploaded PDF's source string, kept from selection time so Generate
// reuses it instead of uploading twice.
const pdfUploadedRaw = ref(null)

// Generate must WAIT for the upload+analysis — clicking through mid-check
// creates the project before the scanned-page consent exists, which is the
// exact bug the at-selection analysis was built to kill. Also true while a
// picked file hasn't finished uploading yet.
const pdfCheckPending = computed(() =>
  wizardSourceType.value === 'pdf_upload' && pdfFile.value && (pdfAnalysing.value || (!pdfUploadedRaw.value && !pdfAnalysis.value)))

// The chosen configuration cannot produce a video: nothing readable and AI
// reading declined (or unavailable on the plan). Refuse at the button, with
// a reason — an async failure minutes later teaches the user nothing.
const pdfDoomed = computed(() => {
  if (wizardSourceType.value !== 'pdf_upload' || !pdfAnalysis.value) return false
  const d = pdfAnalysis.value
  if (d.counts.text > 0) return false
  if (d.vision.pages > 0) return !pdfReadScanned.value
  return true   // zero readable text and no vision available on this plan
})

// Upload + analyse the MOMENT the file is picked. This used to happen inside
// createProject — after Generate — so the scanned-page consent radios were
// computed when it was already too late to consent: every scanned PDF was
// created with pdf_read_scanned=false and failed. Two real users hit it.
async function onPdfSelected(event) {
  pdfFile.value = selectedFile(event)
  pdfUploadedRaw.value = null
  pdfAnalysis.value = null
  if (!pdfFile.value) return
  pdfAnalysing.value = true
  try {
    const raw = await uploadMediaSource(pdfFile.value, 'document')
    pdfUploadedRaw.value = raw
    await analysePdf(raw)   // manages pdfAnalysing for the analysis phase
  } catch (e) {
    // Upload at selection failed — fall back to the old upload-at-create
    // path rather than blocking the wizard.
    pdfUploadedRaw.value = null
    pdfAnalysing.value = false
  }
}

async function analysePdf(sourceRaw) {
  const match = /asset_id:(\d+)/.exec(sourceRaw || '')
  if (!match) return
  pdfAnalysing.value = true
  pdfAnalysis.value = null
  try {
    const res = await api.post('/projects/analyze-pdf', { asset_id: Number(match[1]) })
    pdfAnalysis.value = res.data?.data ?? null
    const d = pdfAnalysis.value
    // Default to NOT spending credits — reading scanned pages is opt-in —
    // EXCEPT when the document has zero readable text: skipping the scanned
    // content then means generating from nothing, a guaranteed failure the
    // old default walked users straight into. Twice, in production.
    pdfReadScanned.value = !!(d && d.counts.text === 0 && d.vision.pages > 0)
  } catch (e) {
    // Analysis is advisory. If it fails, generation still runs on the text
    // layer, so don't block the wizard on it.
    pdfAnalysis.value = null
  } finally {
    pdfAnalysing.value = false
  }
}

async function loadNiches() {
  try {
    const res = await api.get('/niches')
    niches.value = res.data?.data?.niches ?? []
  } catch { niches.value = [] }
}

async function loadBrandKits() {
  try {
    const res = await api.get('/brand-kits')
    brandKits.value = res.data?.data?.brand_kits ?? []
  } catch { brandKits.value = [] }
}

async function loadCharacters() {
  try {
    const res = await api.get('/characters')
    characters.value = res.data?.data?.characters ?? []
  } catch { characters.value = [] }
}

function open(initialSourceType = 'prompt', presetChannelId = null) {
  // If the caller passed initialSourceType='blank' (legacy path from the
  // dashboard's empty-state button), jump straight to the blank-project
  // mini-form. Otherwise default to the new step-0 path picker.
  wizardStep.value = initialSourceType === 'blank' ? 3 : 0
  moreOptionsOpen.value = false
  selectedNicheId.value = null
  customNicheSelected.value = false
  customNicheName.value = ''
  customNicheContext.value = ''
  customNicheVisualStyle.value = ''
  customNicheVoiceTone.value = ''
  customNicheMusicMood.value = ''
  wizardSourceType.value = initialSourceType
  wizardCreateState.value = 'idle'
  wizardCreateError.value = ''
  durationTargetSeconds.value = '60'
  sourceImageAssetIds.value = []
  imageVisualMode.value = 'upload'
  aiBrollStyle.value = 'photorealistic'
  styleTouched.value = false
  voiceTouched.value = false
  reviewScript.value = false
  wizardVoicePrompt.value = ''
  customVisualStyle.value = ''
  globalVisualMode.value = 'ai_images'
  channelId.value = presetChannelId ? String(presetChannelId) : ''
  title.value = ''
  promptText.value = ''
  scriptText.value = ''
  allowScriptEdit.value = false
  // A script handed over from Create ("Make a video with my words as written") lands in Paste a Script.
  try {
    const prefill = JSON.parse(sessionStorage.getItem('wyv_wizard_prefill') || 'null')
    sessionStorage.removeItem('wyv_wizard_prefill')
    if (prefill?.source === 'script' && initialSourceType === 'script' && prefill.text) { scriptText.value = String(prefill.text); wizardStep.value = 1 }
  } catch { /* nothing to carry over */ }
  urlText.value = ''
  audioFile.value = null
  videoFile.value = null
  revokeImagePreviewItems()
  selectedCharacterId.value = ''
  // One-shot defaults reset on every open so a prior session's references
  // and menu state don't bleed into the new project.
  oneShotPrompt.value = ''
  oneShotAnimate.value = true
  oneShotVisualSource.value = 'ai_images'
  oneShotSourceMenuOpen.value = false
  oneShotSourceTouched.value = false
  oneShotAnimateTouched.value = false
  oneShotInferredNote.value = ''
  oneShotAnimateTier.value = 'quick'
  oneShotScenesCount.value = 3
  oneShotReferences.value = []
  oneShotUploading.value.forEach((p) => p.url && URL.revokeObjectURL(p.url))
  oneShotUploading.value = []
  oneShotUploadError.value = ''
  oneShotAddMenuOpen.value = false
  oneShotAspectOpen.value = false
  oneShotAnimMenuOpen.value = false
  oneShotScenesOpen.value = false
  oneShotShowCharacters.value = false
  oneShotPlan.value = null
  oneShotPlanEstimate.value = null
  oneShotIncludeMusic.value = true
  oneShotIncludeCaptions.value = true
  oneShotPlanLoading.value = false
  show.value = true
  loadNiches()
  loadBrandKits()
  loadCharacters()
  loadOneShotCatalogs()
  loadStyleSamples()
  loadWizardVoices()
}

// ── Credit estimate ───────────────────────────────────────
const creditBalance = ref(null)

onMounted(async () => {
  const res = await api.get('/me').catch(() => null)
  creditBalance.value = res?.data?.data?.credits?.balance ?? null
})

const creditEstimate = computed(() => {
  const mode = globalVisualMode.value
  // ai_video is priced by the server (see aiVideoEstimate) — image+animation
  // per scene and animated pacing both live in the backend.
  if (mode === 'ai_video') {
    const e = aiVideoEstimate.value
    return e ? { min: e.credits_min, max: e.credits_max, visualPerScene: e.breakdown?.visual_per_scene ?? 0 } : null
  }
  if (wizardSourceType.value === 'blank') return null
  const e = serverEstimate.value
  if (!e) return null
  // A CSV batch makes one video per row, so its price is that many videos.
  const videos = wizardSourceType.value === 'csv_topic' ? Math.max(1, csvBatch.value.rows.length) : 1
  return { min: e.credits_min * videos, max: e.credits_max * videos, visualPerScene: e.breakdown?.visual_per_scene ?? 0, videos }
})

const canAffordEstimate = computed(() => {
  if (creditBalance.value === null || !creditEstimate.value) return true
  return creditBalance.value >= creditEstimate.value.min
})

// Has the user actually put anything in? Used to protect their work — the
// wizard used to close on any click of the backdrop and reopening resets every
// field, so a stray click threw the whole form away with no warning. A customer
// lost four attempts to it before telling us.
const hasEnteredContent = computed(() => Boolean(
  title.value.trim()
  || promptText.value.trim()
  || scriptText.value.trim()
  || urlText.value.trim()
  || productDescription.value.trim()
  || audioFile.value
  || videoFile.value
  || pdfFile.value
  || csvText.value.trim()
  || imageFiles.value.length
  || sourceImageAssetIds.value.length
  || customNicheName.value.trim()
  || customNicheContext.value.trim()
))

const confirmDiscard = ref(false)

function close() {
  if (wizardCreateState.value === 'loading') return
  confirmDiscard.value = false
  show.value = false
}

/** Cancel / X — confirm first when there's work to lose. */
function requestClose() {
  if (wizardCreateState.value === 'loading') return
  if (hasEnteredContent.value && !confirmDiscard.value) {
    confirmDiscard.value = true
    return
  }
  close()
}

/**
 * Clicking the dark area around the form does nothing at all.
 *
 * It used to close the wizard, and reopening resets every field — a customer
 * lost four attempts that way. Dismissing only ever happens through Cancel or
 * the X, where the intent is unambiguous.
 */
function backdropClick() {
  /* intentionally inert */
}

function wizardNext() {
  if (wizardStep.value === 1 && !selectedNicheId.value && !customNicheSelected.value) return
  wizardStep.value = Math.min(3, wizardStep.value + 1)
}

// Back moves within a path only (Source → Niche, Content → Source). The first screen of each path (Scratch's
// setup, the brief's niche, the one-shot prompt) has no Back: once a way in is picked, the three cards are behind
// you (owner, 2026-10-30). Close with the X instead.
function wizardBack() {
  wizardStep.value = Math.max(1, wizardStep.value - 1)
}

// Step-0 handlers — picking a path.
function pickStartFromScratch() {
  wizardSourceType.value = 'blank'
  wizardStep.value = 3
}
function pickGenerateFromBrief() {
  // Reset back to prompt as the default within Generate so the source-type
  // step doesn't carry 'blank' selected from a previous open.
  if (['blank', 'one_shot_prompt'].includes(wizardSourceType.value)) wizardSourceType.value = 'prompt'
  wizardStep.value = 1
}
function pickOneShotPrompt() {
  wizardSourceType.value = 'one_shot_prompt'
  wizardStep.value = 4   // one-shot form is its own step so it never gets the niche/source UI
}

// One-shot prompt state.
const oneShotPrompt = ref('')
const oneShotAnimate = ref(true)
const oneShotAnimateTier = ref('quick')
// Likeness attestation — required before a spokesperson run, since every scene
// of it makes a face appear to speak. Carried onto the scenes it creates.
const oneShotSpokespersonConsent = ref(false)
// Visual source for the one-shot: AI images (default), stock, or audiogram.
// Animation + reference images only apply to AI images.
const oneShotVisualSource = ref('ai_images')
const ONE_SHOT_VISUAL_SOURCES = [
  { key: 'ai_images',    label: 'AI images',    icon: '🎨', hint: 'generated per scene' },
  { key: 'stock_video',  label: 'Stock video',  icon: '🎞', hint: 'Pexels clips · free' },
  { key: 'stock_images', label: 'Stock images', icon: '🏞', hint: 'Pexels stills · free' },
  { key: 'waveform',     label: 'Audiogram',    icon: '🎧', hint: 'waveform over voice · free' },
]
const oneShotSourceMenuOpen = ref(false)
// Prompt-led inference: pills the user hasn't touched defer to what the
// prompt implies ("make an audiogram…" → waveform; "no animation" → off).
// Touched pills always win.
const oneShotSourceTouched = ref(false)
const oneShotAnimateTouched = ref(false)
const oneShotInferredNote = ref('')
const oneShotIsAiVisuals = computed(() => oneShotVisualSource.value === 'ai_images')
const oneShotSourceMeta = computed(() =>
  ONE_SHOT_VISUAL_SOURCES.find((s) => s.key === oneShotVisualSource.value) ?? ONE_SHOT_VISUAL_SOURCES[0])
// Number of scenes. 1 = instant demo, 3 = DTC ad (default), 5 = narrative,
// 8 = full Reel. Backend caps at 8 (parser quality + cost + concurrency).
const oneShotScenesCount = ref(3)
const ONE_SHOT_SCENE_OPTIONS = [
  { count: 1, label: '1 scene',  hint: 'fastest demo' },
  { count: 3, label: '3 scenes', hint: 'DTC ad shape' },
  { count: 5, label: '5 scenes', hint: 'narrative' },
  { count: 8, label: '8 scenes', hint: 'full Reel ~40s' },
]
const oneShotScenesOpen = ref(false)
// Unified references list — both uploaded images and selected characters
// live here. Backend flattens to source_image_asset_ids + character_ids.
// Each entry: { uid, kind: 'upload'|'character', asset_id?, character_id?,
// thumb?, label }. uid is local-only so we can remove by identity even when
// the same asset/character is added twice (we de-dupe before submit anyway).
const oneShotReferences = ref([])
const oneShotUploadingPhoto = ref(false)
// Local previews of files still uploading — [{uid, url}] with object URLs so
// the picked images appear in the chip strip instantly, spinner overlaid.
const oneShotUploading = ref([])
const oneShotUploadError = ref('')

// Plan-approval step (wizardStep 5). The composer now resolves the prompt
// into a scene plan the user reviews/tweaks before we spend anything.
const oneShotPlan = ref(null)            // { scenes:[{script,visual,motion}], style, music_mood, scenes_count }
const oneShotPlanEstimate = ref(null)    // { with_music, without_music, balance }
const oneShotIncludeMusic = ref(true)
const oneShotIncludeCaptions = ref(true)
const oneShotPlanLoading = ref(false)

// Local UI flags for the composer's pop-overs / expandable sections.
const oneShotAddMenuOpen     = ref(false)
const oneShotAspectOpen      = ref(false)
const oneShotAnimMenuOpen    = ref(false)
const oneShotShowCharacters  = ref(false)

const availableCharacters = ref([])
const ONE_SHOT_ANIM_TIERS = [
  { key: 'quick',         label: 'Wan 2.5',       sub: 'Fast · cheap',      cost: 50,  render: '~30s' },
  { key: 'seedance_lite', label: 'Seedance Lite', sub: 'ByteDance · cheap', cost: 30,  render: '~45s' },
  { key: 'balanced',      label: 'Hailuo 2.3',    sub: 'Best for most',     cost: 35,  render: '~90s' },
  { key: 'seedance_pro',  label: 'Seedance Pro',  sub: 'ByteDance · sharp', cost: 125, render: '~2 min' },
  { key: 'premium',       label: 'Kling 2.1',     sub: 'Cinematic · pro',   cost: 100, render: '~3 min' },
  { key: 'spokesperson',  label: 'Spokesperson',  sub: 'Lip-sync · talking', cost: 130, render: '~3 min' },
]

function animateTierLabel(key) {
  return (ONE_SHOT_ANIM_TIERS.find((m) => m.key === key) || ONE_SHOT_ANIM_TIERS[0]).label
}

async function loadOneShotCatalogs() {
  try {
    const chars = await api.get('/characters').catch(() => null)
    availableCharacters.value = chars?.data?.data?.characters ?? []
  } catch { /* keep empty */ }
}

function closeAddMenu() { oneShotAddMenuOpen.value = false }

function removeOneShotReference(uid) {
  oneShotReferences.value = oneShotReferences.value.filter((r) => r.uid !== uid)
  oneShotUploadError.value = ''
}

function oneShotHasCharacter(charId) {
  return oneShotReferences.value.some((r) => r.kind === 'character' && r.character_id === charId)
}

function toggleOneShotCharacter(c) {
  if (oneShotHasCharacter(c.id)) {
    oneShotReferences.value = oneShotReferences.value.filter(
      (r) => !(r.kind === 'character' && r.character_id === c.id),
    )
    return
  }
  if (oneShotReferences.value.length >= 4) {
    oneShotUploadError.value = 'Up to 4 references — remove one to add another.'
    return
  }
  oneShotReferences.value.push({
    uid: `c-${c.id}-${Date.now()}`,
    kind: 'character',
    character_id: c.id,
    thumb: c.reference_asset?.thumbnail_url ?? null,
    label: c.name,
  })
}

// Multi-file upload. Iterates files, queues them as upload references.
// Skips files >8 MB. Bumps the 4-reference cap as a soft limit.
async function onOneShotPhotoChange(event) {
  const files = Array.from(event.target?.files ?? [])
  if (!files.length) return
  oneShotUploadingPhoto.value = true
  // Instant local previews for the files that fit under the 4-cap (1:1 with
  // the upload loop below, shifted off as each file completes).
  const slots = files.slice(0, Math.max(0, 4 - oneShotReferences.value.length))
  oneShotUploading.value = slots.map((f, i) => ({
    uid: `pv-${Date.now()}-${i}`,
    url: URL.createObjectURL(f),
  }))
  oneShotUploadError.value = ''
  closeAddMenu()
  for (const file of files) {
    if (oneShotReferences.value.length >= 4) {
      oneShotUploadError.value = 'Reached the 4-reference cap — skipped remaining files.'
      break
    }
    if (file.size > 8 * 1024 * 1024) {
      oneShotUploadError.value = `${file.name} is over 8 MB — skipped.`
      const skipped = oneShotUploading.value.shift() // drop its preview chip too
      if (skipped?.url) URL.revokeObjectURL(skipped.url)
      continue
    }
    try {
      const fd = new FormData()
      fd.append('asset_file', file)
      fd.append('asset_type', 'image')
      fd.append('title', file.name.replace(/\.[^.]+$/, ''))
      const res = await api.post('/assets', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      const asset = res.data?.data?.asset
      if (asset?.id) {
        oneShotReferences.value.push({
          uid: `u-${asset.id}-${Date.now()}`,
          kind: 'upload',
          asset_id: asset.id,
          thumb: asset.thumbnail_url || asset.storage_url || null,
          label: asset.title || file.name,
        })
      }
    } catch (e) {
      oneShotUploadError.value = apiErrorMessage(e, `Upload of ${file.name} failed.`)
    } finally {
      const done = oneShotUploading.value.shift()
      if (done?.url) URL.revokeObjectURL(done.url)
    }
  }
  oneShotUploadingPhoto.value = false
  oneShotUploading.value.forEach((p) => p.url && URL.revokeObjectURL(p.url))
  oneShotUploading.value = []
  event.target.value = ''   // allow re-picking the same file
}

// Submit gate: prompt is the only hard requirement now. References are
// optional hints to the model — empty is fine (text-to-image).
const canSubmitOneShot = computed(() => !!oneShotPrompt.value.trim())
// Blocks generation (not the free plan step) until the likeness box is ticked.
const needsOneShotConsent = computed(
  () => oneShotIsAiVisuals.value
    && oneShotAnimate.value
    && oneShotAnimateTier.value === 'spokesperson'
    && !oneShotSpokespersonConsent.value
)

// Helper — collect the reference ids from the unified references list.
function oneShotReferenceIds() {
  return {
    sourceAssetIds: oneShotReferences.value.filter((r) => r.kind === 'upload').map((r) => r.asset_id),
    characterIds:   oneShotReferences.value.filter((r) => r.kind === 'character').map((r) => r.character_id),
  }
}

// Phase 1 — ask the assistant to draft a scene plan. No project is created
// and nothing is spent yet; we just advance to the review step.
async function requestOneShotPlan() {
  if (!canSubmitOneShot.value || oneShotPlanLoading.value) return
  oneShotPlanLoading.value = true
  wizardCreateError.value = ''
  try {
    const { sourceAssetIds, characterIds } = oneShotReferenceIds()
    const res = await api.post('/projects/one-shot/plan', {
      prompt: oneShotPrompt.value.trim(),
      aspect_ratio: aspectRatio.value,
      // Only send what the user explicitly picked — untouched pills are
      // omitted so the backend can infer them from the prompt's own cues.
      ...(oneShotSourceTouched.value ? { visual_source: oneShotVisualSource.value } : {}),
      ...(oneShotAnimateTouched.value ? { animate: oneShotIsAiVisuals.value && oneShotAnimate.value } : {}),
      animation_tier: oneShotAnimateTier.value,
      scenes_count: oneShotScenesCount.value,
      ...(oneShotLanguage.value ? { language: oneShotLanguage.value } : {}),
      ...(oneShotIsAiVisuals.value && sourceAssetIds.length ? { source_image_asset_ids: sourceAssetIds } : {}),
      ...(oneShotIsAiVisuals.value && characterIds.length   ? { character_ids: characterIds }            : {}),
    })
    const data = res.data?.data ?? {}
    oneShotPlan.value = data.plan ?? null
    oneShotPlanEstimate.value = data.estimate ?? null
    oneShotIncludeMusic.value = data.defaults?.include_music ?? true
    oneShotIncludeCaptions.value = data.defaults?.include_captions ?? true
    // Apply what the prompt implied to any untouched pill, and surface it
    // on the plan step so the user can see (and change) what was decided.
    const resolved = data.resolved ?? null
    if (resolved) {
      if (!oneShotSourceTouched.value && resolved.visual_source) {
        oneShotVisualSource.value = resolved.visual_source
      }
      if (!oneShotAnimateTouched.value && typeof resolved.animate === 'boolean') {
        oneShotAnimate.value = resolved.animate
      }
      const bits = []
      const srcMeta = ONE_SHOT_VISUAL_SOURCES.find((s) => s.key === oneShotVisualSource.value)
      if (srcMeta) bits.push(`${srcMeta.icon} ${srcMeta.label}${resolved.source_inferred ? ' (from your prompt)' : ''}`)
      if (oneShotVisualSource.value === 'ai_images') {
        bits.push(oneShotAnimate.value
          ? `🎬 ${animateTierLabel(oneShotAnimateTier.value)}${resolved.animate_inferred ? ' (from your prompt)' : ''}`
          : `🚫 No animation${resolved.animate_inferred ? ' (from your prompt)' : ''}`)
      }
      oneShotInferredNote.value = bits.join(' · ')
    }
    if (oneShotPlan.value) wizardStep.value = 5
    else wizardCreateError.value = 'Could not build a plan — try rephrasing the prompt.'
  } catch (err) {
    wizardCreateError.value = apiErrorMessage(err, 'Could not build a plan. Try again.')
  } finally {
    oneShotPlanLoading.value = false
  }
}

// Credits the current toggles imply — drives the estimate chip + balance gate.
const oneShotPlanCost = computed(() => {
  if (!oneShotPlanEstimate.value) return null
  return oneShotIncludeMusic.value
    ? oneShotPlanEstimate.value.with_music
    : oneShotPlanEstimate.value.without_music
})

// Phase 2 — generate from the approved (possibly edited) plan + toggles.
async function submitOneShot() {
  if (!canSubmitOneShot.value || wizardCreateState.value === 'loading') return
  wizardCreateState.value = 'loading'
  wizardCreateError.value = ''
  try {
    const { sourceAssetIds, characterIds } = oneShotReferenceIds()
    const payload = {
      prompt: oneShotPrompt.value.trim(),
      title: title.value || undefined,
      aspect_ratio: aspectRatio.value,
      visual_source: oneShotVisualSource.value,
      animate: oneShotIsAiVisuals.value && oneShotAnimate.value,
      animation_tier: oneShotAnimateTier.value,
      ...(oneShotAnimateTier.value === 'spokesperson' ? { consent: oneShotSpokespersonConsent.value } : {}),
      scenes_count: oneShotScenesCount.value,
      ...(oneShotLanguage.value ? { language: oneShotLanguage.value } : {}),
      include_music: oneShotIncludeMusic.value,
      include_captions: oneShotIncludeCaptions.value,
      channel_id: channelId.value ? Number(channelId.value) : undefined,
      ...(oneShotIsAiVisuals.value && sourceAssetIds.length ? { source_image_asset_ids: sourceAssetIds } : {}),
      ...(oneShotIsAiVisuals.value && characterIds.length   ? { character_ids: characterIds }            : {}),
      // Send the reviewed plan so the user's edits aren't re-parsed away.
      ...(oneShotPlan.value ? {
        plan: {
          scenes: oneShotPlan.value.scenes.map((s) => ({
            script: s.script, visual: s.visual, motion: s.motion, voice_gender: s.voice_gender,
            // Which named characters appear in this scene (multi-character).
            ...(Array.isArray(s.characters) && s.characters.length ? { characters: s.characters } : {}),
          })),
          style: oneShotPlan.value.style,
          style_explicit: oneShotPlan.value.style_explicit,
          music_mood: oneShotPlan.value.music_mood,
          // Character board sheet — keeps costume/hair consistent across
          // scenes; persisted on the project for the assistant + regens.
          ...(oneShotPlan.value.character_sheet ? { character_sheet: oneShotPlan.value.character_sheet } : {}),
          // Cast — 2+ named people; backend creates a character per member.
          ...(Array.isArray(oneShotPlan.value.cast) && oneShotPlan.value.cast.length ? { cast: oneShotPlan.value.cast } : {}),
        },
      } : {}),
    }
    const res = await api.post('/projects/one-shot', payload)
    const projectId = res.data?.data?.project?.id
    if (projectId) {
      show.value = false
      router.push({
        name: 'generation-progress',
        params: { projectId },
        // no_music drops the music stage from the progress pipeline so it
        // doesn't wait on a job that was never dispatched.
        query: {
          animate: (oneShotIsAiVisuals.value && oneShotAnimate.value) ? '1' : '0',
          vs: oneShotVisualSource.value,
          ...(oneShotIncludeMusic.value ? {} : { no_music: '1' }),
          // So the progress view can label the animation stage "Lip-syncing".
          ...(oneShotAnimate.value && oneShotAnimateTier.value === 'spokesperson' ? { tier: 'spokesperson' } : {}),
        },
      })
    }
  } catch (err) {
    wizardCreateState.value = 'error'
    wizardCreateError.value = apiErrorMessage(err, 'One-shot generation failed.')
  }
}

async function submitWizardProject() {
  if (globalVisualMode.value === 'ai_video' && (aiVideoEstimateLoading.value || !aiVideoEstimate.value)) {
    wizardCreateError.value = 'Wait for a current animation estimate before generating.'
    return
  }
  wizardCreateState.value = 'loading'
  wizardCreateError.value = ''

  const sourceType = wizardSourceType.value
  const rawContent = buildSourceContentRaw(sourceType)
  const hasMedia = (sourceType === 'audio_upload' && audioFile.value)
    || (sourceType === 'video_upload' && videoFile.value)
    || (sourceType === 'pdf_upload' && pdfFile.value)
    || (sourceType === 'images' && imageFiles.value.length > 0)

  if (sourceType !== 'blank' && !rawContent && !hasMedia) {
    wizardCreateState.value = 'error'
    wizardCreateError.value = sourceType === 'product_description' ? "Add your product's name and a line about it, or paste its link." : 'Source content is required.'
    return
  }

  try {
    if (pdfCheckPending.value || pdfDoomed.value) { wizardCreateState.value = 'idle'; return }
    const resolvedSource = await resolveSourceContentRaw(sourceType)
    const payloadFor = (src, rowTitle = null) => ({
      source_type: sourceType,
      source_content_raw: src,
      // The user's answer to "read the scanned pages?" from the dry run.
      // Only meaningful for pdf_upload; harmless elsewhere.
      pdf_read_scanned: wizardSourceType.value === 'pdf_upload' ? pdfReadScanned.value : false,
      allow_script_edit: sourceType === 'script' ? allowScriptEdit.value : false,
      languages: languageSelections.value,
      platform_target: platformTarget.value,
      aspect_ratio: aspectRatio.value,
      ...(selectedNicheId.value ? { niche_id: selectedNicheId.value } : {}),
      ...(selectedCharacterId.value ? { character_id: Number(selectedCharacterId.value) } : {}),
      ...(selectedWizardVoiceKey.value ? { voice_settings_json: { voice_id: selectedWizardVoiceKey.value, ...(wizardVoicePrompt.value ? { voice_prompt: wizardVoicePrompt.value } : {}) } } : {}),
      ...(channelId.value ? { channel_id: Number(channelId.value) } : {}),
      ...(brandKitId.value ? { brand_kit_id: Number(brandKitId.value) } : {}),
      ...(contentGoal.value ? { content_goal: contentGoal.value } : {}),
      ...(customNicheVoiceTone.value ? { tone: customNicheVoiceTone.value } : {}),
      ...(customNicheSelected.value && customNicheMusicMood.value.trim() ? { music_mood: customNicheMusicMood.value.trim() } : {}),
      ...(reviewScript.value && sourceType !== 'blank' ? { review_script: true } : {}),
      ...((rowTitle || title.value) ? { title: rowTitle || title.value } : {}),
      ...(durationTargetSeconds.value ? { duration_target_seconds: Number(durationTargetSeconds.value) } : {}),
      ...(aiBrollStyle.value === 'custom' && customVisualStyle.value.trim()
        ? { custom_visual_style: customVisualStyle.value.trim() }
        : {}),
      ...(sourceType === 'images' && imageVisualMode.value === 'upload' ? { source_image_asset_ids: sourceImageAssetIds.value } : {}),
      ...(sourceType === 'images' && imageVisualMode.value === 'ai'
        ? { visual_type: projectVisualTypeForMode('ai_images'), ai_broll_style: aiBrollStyle.value }
        : {}),
      ...(sourceType !== 'images' && sourceType !== 'blank' && globalVisualMode.value === 'ai_images'
        ? { visual_type: projectVisualTypeForMode('ai_images'), ai_broll_style: aiBrollStyle.value }
        : {}),
      // ai_video sends the MODE, not visual_type — the controller derives the
      // scene type from the mode, and a visual_type here would stomp it.
      ...(sourceType !== 'images' && sourceType !== 'blank' && globalVisualMode.value === 'ai_video'
        ? { visual_generation_mode: 'ai_video', ai_broll_style: aiBrollStyle.value, animate_tier: animateTier.value, animation_pacing: animationPacing.value }
        : {}),
      ...(sourceType !== 'images' && sourceType !== 'blank' && globalVisualMode.value === 'stock_images'
        ? { visual_type: projectVisualTypeForMode('stock_images') }
        : {}),
      // Stock video had no branch at all, so picking it sent no visual field
      // whatsoever — the API stored a null mode and generation fell through to
      // its AI-image default. The user asked for Pexels clips and was charged
      // for generated images. projectVisualTypeForMode already returns
      // 'stock_clip' here; nothing ever called it.
      ...(sourceType !== 'images' && sourceType !== 'blank' && globalVisualMode.value === 'stock_video'
        ? { visual_type: projectVisualTypeForMode('stock_video') }
        : {}),
      ...(sourceType !== 'images' && sourceType !== 'blank' && globalVisualMode.value === 'waveform'
        ? {
            visual_type: projectVisualTypeForMode('waveform'),
            waveform_settings_json: {
              audiogram_style: audiogramStyle.value,
              audiogram_color: audiogramColor.value,
              audiogram_bg: audiogramBg.value,
            },
          }
        : {}),
    })

    // CSV batch: one video per row, made one after another; a refusal (credits run out) stops the rest and says so.
    if (sourceType === 'csv_topic' && csvBatch.value.rows.length > 1) {
      const made = []
      for (const row of csvBatch.value.rows) {
        try {
          const r = await api.post('/projects', payloadFor(withCustomNicheContext([csvBatch.value.header, row].filter(Boolean).join('\n')), csvRowTitle(row) || null))
          if (r.data?.data?.project?.id) made.push(r.data.data.project.id)
        } catch (err) {
          if (!made.length) throw err
          wizardCreateState.value = 'error'
          wizardCreateError.value = `Made ${made.length} of ${csvBatch.value.rows.length} videos; the rest stopped: ${apiErrorMessage(err, 'creation failed')}`
          emit('created', { projectId: made[0], sourceType })
          return
        }
      }
      show.value = false
      wizardCreateState.value = 'success'
      emit('created', { projectId: made[0], sourceType })
      router.push({ name: 'videos' })
      return
    }

    const res = await api.post('/projects', payloadFor(resolvedSource))
    const projectId = res.data?.data?.project?.id
    show.value = false
    wizardCreateState.value = 'success'
    emit('created', { projectId, sourceType })

    if (projectId) {
      if (sourceType === 'blank') {
        router.push({ name: 'project-editor', params: { projectId } })
      } else {
        router.push({ name: 'generation-progress', params: { projectId } })
      }
    }
  } catch (err) {
    wizardCreateState.value = 'error'
    wizardCreateError.value = apiErrorMessage(err, 'Project creation failed.')
  }
}

// The Composer page opens one way in directly: 'scratch' (project setup), 'brief' (niche → source → content) or
// 'oneshot' (the one-scene form), skipping the path picker.
function openPath(path, presetChannelId = null) {
  open('prompt', presetChannelId)
  if (path === 'scratch') pickStartFromScratch()
  else if (path === 'brief') pickGenerateFromBrief()
  else if (path === 'oneshot') pickOneShotPrompt()
}

defineExpose({ open, openPath })
</script>

<template>
  <div v-if="show" class="modal-overlay" @click.self="backdropClick">
    <div :class="['modal', 'wizard-modal', wizardStep === 0 ? 'wizard-modal--wide' : wizardStep >= 4 ? 'wizard-modal--mid' : '']">
      <!-- Pinned to the top while the step scrolls, as Back / Next are pinned to the bottom. -->
      <div class="wizard-head">
      <button
        class="wizard-close"
        type="button"
        aria-label="Close"
        title="Close"
        @click="requestClose"
      >&#10005;</button>

      <div v-if="confirmDiscard && wizardStep !== 0" class="wiz-discard" role="alert">
        <span>Discard what you've entered?</span>
        <button class="btn btn-ghost" type="button" @click="confirmDiscard = false">Keep editing</button>
        <button class="btn btn-ghost danger-btn" type="button" @click="close">Discard</button>
      </div>

      <!-- Step indicator — hidden on the path picker (step 0) and on the
           blank single-step form (since they're one-screen flows). -->
      <div v-if="wizardStep >= 1 && wizardStep <= 3 && wizardSourceType !== 'blank'" class="wizard-steps">
        <div :class="['wizard-step', wizardStep === 1 ? 'active' : wizardStep > 1 ? 'done' : '']">
          <div class="wizard-step-num">{{ wizardStep > 1 ? '✓' : '1' }}</div>
          <span>Pick Niche</span>
        </div>
        <div :class="['wizard-connector', wizardStep > 1 ? 'done' : '']"></div>
        <div :class="['wizard-step', wizardStep === 2 ? 'active' : wizardStep > 2 ? 'done' : '']">
          <div class="wizard-step-num">{{ wizardStep > 2 ? '✓' : '2' }}</div>
          <span>Source</span>
        </div>
        <div :class="['wizard-connector', wizardStep > 2 ? 'done' : '']"></div>
        <div :class="['wizard-step', wizardStep === 3 ? 'active' : '']">
          <div class="wizard-step-num">3</div>
          <span>Content</span>
        </div>
      </div>
      </div>

      <!-- Step 0: Path Picker -->
      <div v-if="wizardStep === 0">
        <div class="modal-title">New Video</div>
        <div class="modal-subtitle">How do you want to start?</div>

        <div class="path-picker-grid path-picker-grid-3">
          <div class="path-card" role="button" tabindex="0"
               @click="pickStartFromScratch"
               @keydown.enter="pickStartFromScratch">
            <div class="path-card-icon">🎬</div>
            <div class="path-card-title">Start from Scratch</div>
            <div class="path-card-desc">Build every scene yourself. Pick a title and format, then drop straight into the editor.</div>
            <div class="path-card-tags">
              <span class="path-card-tag">Full control</span>
              <span class="path-card-tag">Manual scenes</span>
            </div>
          </div>

          <div class="path-card path-card-featured" role="button" tabindex="0"
               @click="pickGenerateFromBrief"
               @keydown.enter="pickGenerateFromBrief">
            <div class="path-card-badge">Most popular</div>
            <div class="path-card-icon">✦</div>
            <div class="path-card-title">Generate from a brief</div>
            <div class="path-card-desc">Tell us your topic and we'll write the script, break it into scenes, and pre-fill visuals.</div>
            <div class="path-card-tags">
              <span class="path-card-tag">Script + scenes</span>
              <span class="path-card-tag">Niche presets</span>
              <span class="path-card-tag">~90s setup</span>
            </div>
          </div>

          <div class="path-card" role="button" tabindex="0"
               @click="pickOneShotPrompt"
               @keydown.enter="pickOneShotPrompt">
            <div class="path-card-icon">⚡</div>
            <div class="path-card-title">One-shot from a prompt</div>
            <div class="path-card-desc">Type one line and get back a single scene with AI image, animation, voice, and music. ~90 seconds end-to-end.</div>
            <div class="path-card-tags">
              <span class="path-card-tag">Instant demo</span>
              <span class="path-card-tag">One scene</span>
              <span class="path-card-tag">Full pipeline</span>
            </div>
          </div>
        </div>

        <div class="modal-actions">
          <template v-if="confirmDiscard">
            <span class="discard-warn">Discard what you've entered?</span>
            <button class="btn btn-ghost" type="button" @click="confirmDiscard = false">Keep editing</button>
            <button class="btn btn-ghost danger-btn" type="button" @click="close">Discard</button>
          </template>
          <button v-else class="btn btn-ghost" type="button" @click="requestClose">Cancel</button>
        </div>
      </div>

      <!-- Step 4: One-shot prompt — Claude-input-box style composer.
           One prompt box. References (uploads + characters) live as chips
           inside it. Settings collapse below. -->
      <div v-else-if="wizardStep === 4">
        <div class="section-title">⚡ One-shot</div>
        <div class="section-subtitle">Describe what you want. Add reference photos or characters if you have them.</div>

        <!-- Composer: textarea + chip strip + footer toolbar. Mirrors the
             Claude prompt-box pattern: one rounded container, chips at the
             top, prompt body, action row at the bottom. -->
        <div class="composer">
          <!-- Reference chips — also visible mid-upload so picking files gives
               immediate feedback in the composer (placeholder chips + counter). -->
          <div v-if="oneShotIsAiVisuals && (oneShotReferences.length || oneShotUploading.length)" class="composer-chips">
            <div v-for="ref in oneShotReferences" :key="ref.uid" class="ref-chip" :title="ref.label">
              <img v-if="ref.thumb" :src="ref.thumb" :alt="ref.label" class="ref-chip-thumb" />
              <span v-else class="ref-chip-glyph">{{ ref.kind === 'character' ? '👤' : '📷' }}</span>
              <span class="ref-chip-label">{{ ref.label }}</span>
              <button type="button" class="ref-chip-remove" @click="removeOneShotReference(ref.uid)" :title="`Remove ${ref.label}`">×</button>
            </div>
            <!-- Files still uploading: local preview + spinner overlay -->
            <div v-for="up in oneShotUploading" :key="up.uid" class="ref-chip ref-chip--uploading">
              <span class="ref-chip-thumb-wrap">
                <img :src="up.url" alt="" class="ref-chip-thumb" />
                <span class="ref-chip-spinner ref-chip-spinner--overlay"></span>
              </span>
              <span class="ref-chip-label">Uploading…</span>
            </div>
            <span class="ref-chip-count" :title="'Up to 4 reference images'">{{ oneShotReferences.length + oneShotUploading.length }}/4</span>
          </div>

          <textarea
            v-model="oneShotPrompt"
            class="composer-textarea"
            rows="4"
            maxlength="8000"
            placeholder="e.g. a calm founder explaining her morning ritual in a sunlit kitchen — or paste a product URL: '5-scene ad for https://yourproduct.com'"
            @keydown.meta.enter="requestOneShotPlan"
            @keydown.ctrl.enter="requestOneShotPlan"
          ></textarea>

          <!-- Toolbar: + Add (popover), aspect ratio chip, animate model chip, char count -->
          <div class="composer-toolbar">
            <div class="composer-tools-left">
              <!-- + Add references — popover menu (AI images only: references steer image generation) -->
              <div v-if="oneShotIsAiVisuals" class="composer-add">
                <button type="button" class="composer-add-btn" @click="oneShotAddMenuOpen = !oneShotAddMenuOpen" :disabled="oneShotReferences.length >= 4" :title="oneShotReferences.length >= 4 ? 'Up to 4 references' : 'Add reference image or character'">+</button>
                <div v-if="oneShotAddMenuOpen" class="composer-add-menu">
                  <label class="composer-add-item">
                    <span>📷</span><span>Upload image{{ oneShotUploadingPhoto ? '…' : '' }} <em class="composer-add-hint">up to 4</em></span>
                    <input type="file" accept="image/*" multiple class="hidden-file-input" @change="onOneShotPhotoChange" :disabled="oneShotUploadingPhoto" />
                  </label>
                  <button v-if="availableCharacters.length" type="button" class="composer-add-item" @click="oneShotShowCharacters = !oneShotShowCharacters">
                    <span>👤</span><span>{{ oneShotShowCharacters ? 'Hide characters' : 'Pick character' }}</span>
                  </button>
                  <div v-else class="composer-add-item composer-add-item--empty">
                    <span>👤</span><span>No characters saved yet</span>
                  </div>
                </div>
              </div>

              <!-- Visual source dropdown — AI images / stock / audiogram -->
              <div class="composer-pill-wrap">
                <button type="button" class="composer-pill" @click="oneShotSourceMenuOpen = !oneShotSourceMenuOpen">
                  <span>{{ oneShotSourceMeta.icon }} {{ oneShotSourceMeta.label }}</span><span class="composer-pill-caret">▾</span>
                </button>
                <div v-if="oneShotSourceMenuOpen" class="composer-pill-menu composer-pill-menu--wide">
                  <button v-for="s in ONE_SHOT_VISUAL_SOURCES" :key="s.key" type="button" :class="['composer-pill-option', oneShotVisualSource === s.key ? 'selected' : '']" @click="oneShotVisualSource = s.key; oneShotSourceTouched = true; oneShotSourceMenuOpen = false">
                    <span>{{ s.icon }} {{ s.label }}</span><span class="composer-pill-option-sub">{{ s.hint }}</span>
                  </button>
                </div>
              </div>

              <!-- Aspect ratio dropdown — compact -->
              <div class="composer-pill-wrap">
                <button type="button" class="composer-pill" @click="oneShotAspectOpen = !oneShotAspectOpen">
                  <span><svg width="13" height="13" viewBox="0 0 18 18" class="aspect-ico" aria-hidden="true"><rect :x="aspectIcon(aspectRatio).x" :y="aspectIcon(aspectRatio).y" :width="aspectIcon(aspectRatio).w" :height="aspectIcon(aspectRatio).h" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>{{ aspectRatio }}</span><span class="composer-pill-caret">▾</span>
                </button>
                <div v-if="oneShotAspectOpen" class="composer-pill-menu">
                  <button v-for="r in ['9:16','1:1','4:5','16:9']" :key="r" type="button" :class="['composer-pill-option', aspectRatio === r ? 'selected' : '']" @click="aspectRatio = r; oneShotAspectOpen = false"><svg width="13" height="13" viewBox="0 0 18 18" class="aspect-ico" aria-hidden="true"><rect :x="aspectIcon(r).x" :y="aspectIcon(r).y" :width="aspectIcon(r).w" :height="aspectIcon(r).h" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>{{ r }}</button>
                </div>
              </div>

              <!-- Scenes dropdown -->
              <div class="composer-pill-wrap">
                <button type="button" class="composer-pill" @click="oneShotScenesOpen = !oneShotScenesOpen">
                  <span>🎞 {{ oneShotScenesCount }} scene{{ oneShotScenesCount > 1 ? 's' : '' }}</span><span class="composer-pill-caret">▾</span>
                </button>
                <div v-if="oneShotScenesOpen" class="composer-pill-menu composer-pill-menu--wide">
                  <button v-for="o in ONE_SHOT_SCENE_OPTIONS" :key="o.count" type="button" :class="['composer-pill-option', oneShotScenesCount === o.count ? 'selected' : '']" @click="oneShotScenesCount = o.count; oneShotScenesOpen = false">
                    <span>{{ o.label }}</span><span class="composer-pill-option-sub">{{ o.hint }}</span>
                  </button>
                </div>
              </div>

              <!-- Language -->
              <div class="composer-pill-wrap">
                <button type="button" class="composer-pill" @click="oneShotLangOpen = !oneShotLangOpen">
                  <span>🌐 {{ oneShotLanguage ? languageLabel(oneShotLanguage) : 'Language: from prompt' }}</span><span class="composer-pill-caret">▾</span>
                </button>
                <div v-if="oneShotLangOpen" class="composer-pill-menu">
                  <button type="button" :class="['composer-pill-option', !oneShotLanguage ? 'selected' : '']" @click="oneShotLanguage = null; oneShotLangOpen = false">
                    <span>From the prompt</span>
                  </button>
                  <button v-for="l in LANGUAGES" :key="l.value" type="button" :class="['composer-pill-option', oneShotLanguage === l.value ? 'selected' : '']" @click="oneShotLanguage = l.value; oneShotLangOpen = false">
                    <span>{{ l.label }}</span>
                  </button>
                </div>
              </div>

              <!-- Animate dropdown — model + on/off in one control (AI images only) -->
              <div v-if="oneShotIsAiVisuals" class="composer-pill-wrap">
                <button type="button" class="composer-pill" @click="oneShotAnimMenuOpen = !oneShotAnimMenuOpen">
                  <span>🎬 {{ oneShotAnimate ? animateTierLabel(oneShotAnimateTier) : 'No animation' }}</span><span class="composer-pill-caret">▾</span>
                </button>
                <div v-if="oneShotAnimMenuOpen" class="composer-pill-menu composer-pill-menu--wide">
                  <button type="button" :class="['composer-pill-option', !oneShotAnimate ? 'selected' : '']" @click="oneShotAnimate = false; oneShotAnimateTouched = true; oneShotAnimMenuOpen = false">
                    <span>No animation</span><span class="composer-pill-option-sub">image only</span>
                  </button>
                  <button v-for="m in ONE_SHOT_ANIM_TIERS" :key="m.key" type="button" :class="['composer-pill-option', oneShotAnimate && oneShotAnimateTier === m.key ? 'selected' : '']" @click="oneShotAnimate = true; oneShotAnimateTier = m.key; oneShotAnimateTouched = true; oneShotAnimMenuOpen = false">
                    <span>{{ m.label }}</span><span class="composer-pill-option-sub">{{ m.cost }} cr · {{ m.render }}</span>
                  </button>
                </div>
              </div>
            </div>

            <div class="composer-tools-right">
              <span class="composer-count">{{ oneShotPrompt.length }}/8000</span>
            </div>
          </div>
        </div>

        <!-- Inline upload error (sits below composer) -->
        <div v-if="oneShotUploadError" class="modal-error" style="margin-top:10px;">{{ oneShotUploadError }}</div>

        <!-- Spokesperson: reassure that lip-sync renders into the final export -->
        <div v-if="oneShotIsAiVisuals && oneShotAnimate && oneShotAnimateTier === 'spokesperson'" class="spokesperson-note">
          🎙 Each scene's character will speak its voiceover with synced lips — generated after the voice and baked into the final exported video.
        </div>

        <!-- Character picker — only when user expanded it from the + menu.
             Multi-select; clicking a card toggles it in/out of refs. -->
        <div v-if="oneShotIsAiVisuals && oneShotShowCharacters && availableCharacters.length" style="margin-top:14px;">
          <div class="micro-section-label">Pick characters as references</div>
          <div class="character-pick-grid">
            <div
              v-for="c in availableCharacters"
              :key="c.id"
              :class="['character-pick-card', oneShotHasCharacter(c.id) ? 'selected' : '', !c.reference_asset?.thumbnail_url ? 'no-thumb' : '']"
              @click="toggleOneShotCharacter(c)"
              :title="c.description || c.name"
            >
              <div class="character-pick-thumb">
                <img v-if="c.reference_asset?.thumbnail_url" :src="c.reference_asset.thumbnail_url" :alt="c.name" />
                <span v-else>👤</span>
                <div v-if="oneShotHasCharacter(c.id)" class="character-pick-check">✓</div>
              </div>
              <div class="character-pick-name">{{ c.name }}</div>
            </div>
          </div>
        </div>

        <div v-if="wizardCreateError" class="modal-error" style="margin-top:14px;">{{ wizardCreateError }}</div>

        <div class="modal-actions">
          <button class="btn btn-primary" type="button" :disabled="!canSubmitOneShot || oneShotPlanLoading" @click="requestOneShotPlan">
            {{ oneShotPlanLoading ? 'Drafting plan…' : 'Review plan →' }}
          </button>
        </div>
      </div>

      <!-- Step 5: One-shot plan review — assistant drafts the scenes; user
           tweaks scripts + toggles captions/sounds before spending. -->
      <div v-else-if="wizardStep === 5 && oneShotPlan">
        <div class="section-title">🤖 Here's the plan</div>
        <div class="section-subtitle">Tweak the lines, toggle captions or sounds, then generate. You can refine everything in the editor afterward.</div>
        <div v-if="oneShotInferredNote" class="plan-inferred-note">{{ oneShotInferredNote }} <button type="button" class="plan-inferred-back" @click="wizardStep = 4">change</button></div>

        <div class="plan-scenes">
          <div v-for="(s, i) in oneShotPlan.scenes" :key="i" class="plan-scene">
            <div class="plan-scene-num">Scene {{ i + 1 }}</div>
            <textarea
              v-model="s.script"
              class="plan-scene-script"
              rows="2"
              maxlength="1000"
              :placeholder="`What the voice says in scene ${i + 1}`"
            ></textarea>
            <div class="plan-scene-visual-wrap">
              <button type="button" class="plan-scene-toggle" @click="s._editVisuals = !s._editVisuals">
                {{ s._editVisuals ? '▾' : '▸' }} 🎨 Image{{ oneShotAnimate ? ' & motion' : '' }} prompt
              </button>
              <div v-if="!s._editVisuals" class="plan-scene-visual" :title="s.visual">{{ s.visual }}</div>
              <div v-else class="plan-scene-edit">
                <label class="plan-scene-edit-label">Image prompt</label>
                <textarea v-model="s.visual" class="plan-scene-edit-area" rows="4" maxlength="2000" placeholder="What the image shows — be vivid (subject, setting, lighting, mood, style)"></textarea>
                <template v-if="oneShotAnimate">
                  <label class="plan-scene-edit-label">Motion / animation prompt</label>
                  <input type="text" v-model="s.motion" class="plan-scene-edit-input" maxlength="300" placeholder="e.g. slow camera push-in, subtle hair drift" />
                </template>
              </div>
            </div>
          </div>
        </div>

        <div class="plan-toggles">
          <label class="plan-toggle">
            <input type="checkbox" v-model="oneShotIncludeCaptions" />
            <span>On-screen captions</span>
          </label>
          <label class="plan-toggle">
            <input type="checkbox" v-model="oneShotIncludeMusic" />
            <span>Background music<span v-if="oneShotIncludeMusic && oneShotPlan.music_mood" class="plan-toggle-mood"> · {{ oneShotPlan.music_mood }}</span></span>
          </label>
        </div>

        <div class="plan-meta">
          <span class="plan-meta-style">🎨 {{ oneShotPlan.style }}</span>
          <span v-if="oneShotPlanCost !== null" class="plan-meta-cost">~{{ oneShotPlanCost }} cr</span>
        </div>

        <label v-if="oneShotIsAiVisuals && oneShotAnimate && oneShotAnimateTier === 'spokesperson'" class="spokesperson-consent">
          <input type="checkbox" v-model="oneShotSpokespersonConsent">
          <span>
            I have the rights and consent to make this person appear to speak.
            <a href="/synthetic-media" target="_blank" rel="noopener">Synthetic media policy</a>
          </span>
        </label>

        <div v-if="wizardCreateError" class="modal-error" style="margin-top:14px;">{{ wizardCreateError }}</div>

        <div class="modal-actions">
          <button class="btn btn-ghost" type="button" @click="wizardStep = 4">← Edit prompt</button>
          <button class="btn btn-primary" type="button" :disabled="wizardCreateState === 'loading' || needsOneShotConsent" @click="submitOneShot">
            {{ wizardCreateState === 'loading' ? 'Generating…' : '⚡ Generate' }}
          </button>
        </div>
      </div>

      <!-- Step 1: Pick Niche -->
      <div v-else-if="wizardStep === 1">
        <div class="modal-title">Pick your niche</div>
        <div class="modal-subtitle">We set visuals, voice, captions and music to suit it. You can change any of them later.</div>
        <div class="niche-grid">
          <div
            v-for="niche in niches"
            :key="niche.id"
            :class="['niche-card', selectedNicheId === niche.id ? 'selected' : '']"
            role="button"
            tabindex="0"
            @click="selectSeededNiche(niche.id)"
            @keydown.enter="selectSeededNiche(niche.id)"
          >
            <div class="niche-selected-check">✓</div>
            <span class="niche-emoji">{{ niche.icon_emoji }}</span>
            <div class="niche-name">{{ niche.name }}</div>
            <div class="niche-desc">{{ niche.description }}</div>
            <div class="niche-tags">
              <span v-for="tag in nicheTagsFor(niche)" :key="tag" class="niche-tag">{{ tag }}</span>
            </div>
          </div>
          <div
            :class="['niche-card custom-niche-card', customNicheSelected ? 'selected' : '']"
            role="button"
            tabindex="0"
            @click="selectCustomNiche"
            @keydown.enter="selectCustomNiche"
          >
            <div class="niche-selected-check">✓</div>
            <span class="niche-emoji">✨</span>
            <div class="niche-name">Other / Custom</div>
            <div class="niche-desc">Use your own niche and describe the style.</div>
            <div class="niche-tags">
              <span class="niche-tag">Your topic</span>
              <span class="niche-tag">Custom defaults</span>
            </div>
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-primary" type="button" :disabled="!selectedNicheId && !customNicheSelected" @click="wizardNext">Continue →</button>
        </div>
      </div>

      <!-- Step 2: Source Type -->
      <div v-if="wizardStep === 2">
        <div class="section-title">What are you starting from?</div>
        <div class="section-subtitle">We turn it into a script and scenes.</div>
        <div v-if="selectedNiche" class="niche-preset-banner">
          <span>{{ selectedNiche.icon_emoji }}</span>
          <span>Loaded <strong>{{ selectedNiche.name }}</strong>
            <template v-if="selectedNiche.default_visual_style"> — {{ selectedNiche.default_visual_style }} visuals</template>
            <template v-if="selectedNiche.default_voice_tone">, {{ selectedNiche.default_voice_tone }} voice</template>
            <template v-if="selectedNiche.default_music_mood">, {{ selectedNiche.default_music_mood }} music</template>
          </span>
        </div>
        <div v-else-if="customNicheSelected" class="niche-preset-banner">
          <span>✨</span>
          <span>Loaded <strong>Custom niche</strong>
            <template v-if="customNicheSummary"> — {{ customNicheSummary }}</template>
            <template v-else> — describe it on the next step</template>
          </span>
        </div>
        <div class="source-type-grid">
          <div
            v-for="opt in sourceOptions"
            :key="opt.key"
            :class="['source-type-opt', wizardSourceType === opt.key ? 'selected' : '']"
            role="button"
            tabindex="0"
            @click="setWizardSourceType(opt.key)"
            @keydown.enter="setWizardSourceType(opt.key)"
          >
            <span class="source-type-ico">{{ opt.icon }}</span>
            <div class="source-type-name">{{ opt.label }}</div>
            <div class="source-type-hint">{{ opt.hint }}</div>
          </div>
        </div>
        <div class="modal-actions">
          <button class="btn btn-ghost" type="button" @click="wizardBack">← Back</button>
          <button class="btn btn-primary" type="button" @click="wizardNext">Continue →</button>
        </div>
      </div>

      <!-- Step 3: Content Entry -->
      <div v-if="wizardStep === 3">
        <div class="section-title">{{ wizardSourceType === 'blank' ? 'Set up your project' : 'Enter your content' }}</div>
        <div class="section-subtitle">{{ wizardSourceType === 'blank' ? "Pick your format and channel — you'll build scenes in the editor." : 'Almost done — fill in your content and confirm settings.' }}</div>

        <div v-if="customNicheSelected" class="custom-niche-panel">
          <div class="custom-niche-header">
            <span>✨</span>
            <div>
              <div class="custom-niche-title">Custom niche</div>
              <div class="custom-niche-copy">Describe the channel lane and the defaults WyvStudio should lean toward.</div>
            </div>
          </div>
          <div class="settings-2col mt">
            <label class="input-label-wrap">
              <span class="input-label">Niche name</span>
              <input v-model="customNicheName" class="field-input" type="text" placeholder="e.g. Luxury real estate tips" />
            </label>
            <div class="input-label-wrap">
              <span class="input-label">Visual style <span class="input-optional">· optional</span></span>
              <div class="niche-select">
                <button type="button" class="niche-select-trigger" @click="openNicheDropdown = openNicheDropdown === 'visual' ? '' : 'visual'">
                  <span class="niche-select-value" :class="customNicheVisualStyle ? '' : 'niche-select-placeholder'">{{ customNicheVisualStyle || 'Select visual styles…' }}</span>
                  <span class="composer-pill-caret">▾</span>
                </button>
                <template v-if="openNicheDropdown === 'visual'">
                  <div class="niche-select-backdrop" @click="openNicheDropdown = ''"></div>
                  <div class="niche-select-menu">
                    <button v-for="opt in VISUAL_STYLE_OPTS" :key="opt" type="button"
                      :class="['niche-select-option', nicheChipActive(customNicheVisualStyle, opt) ? 'selected' : '']"
                      @click.stop="customNicheVisualStyle = toggleNicheChip(customNicheVisualStyle, opt)">
                      <span>{{ opt }}</span>
                      <span v-if="nicheChipActive(customNicheVisualStyle, opt)" class="niche-select-check">✓</span>
                    </button>
                  </div>
                </template>
              </div>
            </div>
          </div>
          <div class="settings-2col mt">
            <div class="input-label-wrap">
              <span class="input-label">Voice tone <span class="input-optional">· optional</span></span>
              <div class="niche-select">
                <button type="button" class="niche-select-trigger" @click="openNicheDropdown = openNicheDropdown === 'voice' ? '' : 'voice'">
                  <span class="niche-select-value" :class="customNicheVoiceTone ? '' : 'niche-select-placeholder'">{{ customNicheVoiceTone || 'Select voice tones…' }}</span>
                  <span class="composer-pill-caret">▾</span>
                </button>
                <template v-if="openNicheDropdown === 'voice'">
                  <div class="niche-select-backdrop" @click="openNicheDropdown = ''"></div>
                  <div class="niche-select-menu">
                    <button v-for="opt in VOICE_TONE_OPTS" :key="opt" type="button"
                      :class="['niche-select-option', nicheChipActive(customNicheVoiceTone, opt) ? 'selected' : '']"
                      @click.stop="customNicheVoiceTone = toggleNicheChip(customNicheVoiceTone, opt)">
                      <span>{{ opt }}</span>
                      <span v-if="nicheChipActive(customNicheVoiceTone, opt)" class="niche-select-check">✓</span>
                    </button>
                  </div>
                </template>
              </div>
            </div>
            <div class="input-label-wrap">
              <span class="input-label">Music mood <span class="input-optional">· optional</span></span>
              <div class="niche-select">
                <button type="button" class="niche-select-trigger" @click="openNicheDropdown = openNicheDropdown === 'music' ? '' : 'music'">
                  <span class="niche-select-value" :class="customNicheMusicMood ? '' : 'niche-select-placeholder'">{{ customNicheMusicMood || 'Select music moods…' }}</span>
                  <span class="composer-pill-caret">▾</span>
                </button>
                <template v-if="openNicheDropdown === 'music'">
                  <div class="niche-select-backdrop" @click="openNicheDropdown = ''"></div>
                  <div class="niche-select-menu">
                    <button v-for="opt in MUSIC_MOOD_OPTS" :key="opt" type="button"
                      :class="['niche-select-option', nicheChipActive(customNicheMusicMood, opt) ? 'selected' : '']"
                      @click.stop="customNicheMusicMood = toggleNicheChip(customNicheMusicMood, opt)">
                      <span>{{ opt }}</span>
                      <span v-if="nicheChipActive(customNicheMusicMood, opt)" class="niche-select-check">✓</span>
                    </button>
                  </div>
                </template>
              </div>
            </div>
          </div>
          <label class="input-label-wrap mt">
            <span class="input-label">Describe your niche</span>
            <textarea v-model="customNicheContext" class="field-input textarea" rows="3" placeholder="e.g. Short practical advice for first-time investors buying luxury apartments in Dubai."></textarea>
          </label>
        </div>

        <!-- Content input by source type -->
        <label v-if="wizardSourceType === 'blank'" class="input-label-wrap">
          <span class="input-label">Title <span class="input-optional">· optional</span></span>
          <input v-model="title" class="field-input" type="text" placeholder="Untitled video" />
        </label>
        <div v-else-if="wizardSourceType === 'prompt'" class="input-group">
          <label class="input-label">What's your video about?</label>
          <textarea v-model="promptText" class="field-input textarea" rows="5" placeholder="e.g. The mysterious disappearance of the Beaumont family in 1966…"></textarea>
          <div v-if="promptIsScript" class="script-detect">
            <span>This looks like your own script (about {{ spokenSeconds(promptText) }} seconds spoken). Keep your exact words?</span>
            <button type="button" class="script-detect-btn" @click="usePromptAsScript">Use it as my script</button>
          </div>
        </div>
        <div v-else-if="wizardSourceType === 'script'" class="input-group">
          <label class="input-label">Paste your script</label>
          <textarea v-model="scriptText" class="field-input textarea" rows="6" placeholder="Each paragraph will become a scene…"></textarea>
          <label class="script-edit-toggle">
            <input type="checkbox" v-model="allowScriptEdit" />
            <span>Let AI polish my script <span class="script-edit-hint">— off keeps your exact words; on lightly improves flow &amp; hook</span></span>
          </label>
        </div>
        <div v-else-if="wizardSourceType === 'url'" class="input-group">
          <label class="input-label">Article or page URL</label>
          <input v-model="urlText" type="url" class="field-input" placeholder="https://…" />
          <div class="hint-box">AI will extract the main body text and structure it into scenes matching your niche template.</div>
        </div>
        <div v-else-if="wizardSourceType === 'images'" class="input-group">
          <div class="image-mode-toggle">
            <button :class="['image-mode-btn', imageVisualMode === 'upload' ? 'active' : '']" type="button" @click="imageVisualMode = 'upload'">Upload reference images</button>
            <button :class="['image-mode-btn', imageVisualMode === 'ai' ? 'active' : '']" type="button" @click="imageVisualMode = 'ai'">Generate AI B-roll</button>
          </div>

          <template v-if="imageVisualMode === 'upload'">
            <div class="image-ai-hint">
              <span>✦</span>
              <span><strong>Reference images</strong> — AI analyses your photos to match the look, character, and aesthetic when generating visuals for each scene. Upload 1–15 images.</span>
            </div>
            <div v-if="imagePreviewItems.length > 0" class="image-preview-grid">
              <div v-for="item in imagePreviewItems" :key="item.key" class="image-preview-thumb">
                <img :src="item.url" :alt="item.name" />
                <div class="image-preview-name">{{ item.name }}</div>
              </div>
              <label v-if="imageFiles.length < 15" class="image-preview-add">
                +
                <input class="hidden-file-input" type="file" accept="image/*" multiple @change="appendImageFiles(selectedFiles($event))" />
              </label>
            </div>
            <label class="image-upload-zone">
              <div class="image-upload-zone-ico">🖼️</div>
              <div class="image-upload-zone-title">Drop images here or click to browse</div>
              <div class="image-upload-zone-hint">JPG, PNG, WEBP · max 10MB each · up to 15 images</div>
              <input class="hidden-file-input" type="file" accept="image/*" multiple @change="setImageFiles(selectedFiles($event))" />
            </label>
          </template>

          <template v-else>
            <div class="image-ai-hint">
              <span>✦</span>
              <span><strong>AI B-roll</strong> generates a new image for every scene in the video. Pick a visual style, then describe what the short video should be about — AI writes the script and renders the scenes from there. If you've picked a Recurring Character above, they'll appear in every generated scene.</span>
            </div>
            <div class="input-label" style="margin-bottom:8px;">Select the B-roll style</div>
            <div class="ai-broll-grid">
              <button
                v-for="style in aiBrollStyleOptions"
                :key="style.key"
                :class="['ai-broll-card', aiBrollStyle === style.key ? 'selected' : '']"
                :style="{ '--style-tone': style.tone }"
                type="button"
                @click="aiBrollStyle = style.key; styleTouched = true"
              >
                <span class="ai-broll-art" :style="styleSampleByKey[style.key] ? { backgroundImage: `url(${styleSampleByKey[style.key]})`, backgroundSize: 'cover', backgroundPosition: 'center 25%' } : {}"></span>
                <span class="ai-broll-label">{{ style.label }}</span>
                <span class="ai-broll-hint">{{ style.hint }}</span>
              </button>
            </div>
            <div v-if="aiBrollStyle === 'custom'" class="custom-style-panel">
              <label class="input-label-wrap">
                <span class="input-label">Custom visual style</span>
                <textarea
                  v-model="customVisualStyle"
                  class="field-input textarea"
                  rows="2"
                  maxlength="500"
                  placeholder="e.g. moody Wong Kar-wai film stills, neon-drenched alleys, slow shutter, 35mm grain"
                ></textarea>
                <div class="hint-box">This text is appended to every scene's image prompt in place of a preset descriptor. Be concrete — name the director, film stock, mood, color grade.</div>
              </label>
            </div>
          </template>

          <label class="input-label-wrap">
            <span class="input-label">{{ imageVisualMode === 'ai' ? 'What should the video be about?' : 'What is the video about?' }}</span>
            <textarea v-model="imageContext" class="field-input textarea" rows="3" :placeholder="imageVisualMode === 'ai' ? 'e.g. 7 strange facts about abandoned castles in Europe…' : 'e.g. A productivity guide for remote workers…'"></textarea>
          </label>
        </div>
        <div v-else-if="wizardSourceType === 'csv_topic'" class="input-group">
          <label class="input-label">CSV Topics</label>
          <textarea v-model="csvText" class="field-input textarea" rows="5" placeholder="topic,angle,hook"></textarea>
          <p v-if="csvBatch.rows.length" class="input-hint">
            {{ csvBatch.rows.length === 1 ? 'One video, from this row.' : `${csvBatch.rows.length} videos, one per row, with the same settings.` }}
            <template v-if="csvBatch.dropped"> Up to {{ CSV_BATCH_MAX }} at a time: the last {{ csvBatch.dropped }} rows are left out.</template>
          </p>
        </div>
        <div v-else-if="wizardSourceType === 'product_description'" class="input-group">
          <div class="form-grid">
            <label class="input-label-wrap"><span class="input-label">Product name</span><input v-model="productName" class="field-input" type="text" /></label>
            <label class="input-label-wrap"><span class="input-label">Product URL</span><input v-model="productUrl" class="field-input" type="url" /></label>
          </div>
          <label class="input-label-wrap mt"><span class="input-label">Description</span><textarea v-model="productDescription" class="field-input textarea" rows="3"></textarea></label>
          <label class="input-label-wrap mt"><span class="input-label">Target audience</span><input v-model="targetAudience" class="field-input" type="text" /></label>
        </div>
        <div v-else-if="wizardSourceType === 'audio_upload'" class="input-group">
          <label class="input-label">Upload audio file</label>
          <label class="upload-zone upload-zone-input">
            <span>{{ audioFile ? audioFile.name : '🎙️  Drop your audio file here — MP3, WAV, M4A · max 500MB' }}</span>
            <input class="hidden-file-input" type="file" accept="audio/*" @change="audioFile = selectedFile($event)" />
          </label>
        </div>
        <div v-else-if="wizardSourceType === 'video_upload'" class="input-group">
          <label class="input-label">Upload video file</label>
          <label class="upload-zone upload-zone-input">
            <span>{{ videoFile ? videoFile.name : '🎬  Drop your video file here — MP4, MOV · max 2GB' }}</span>
            <input class="hidden-file-input" type="file" accept="video/*" @change="videoFile = selectedFile($event)" />
          </label>
        </div>

        <div v-else-if="wizardSourceType === 'pdf_upload'" class="input-group">
          <label class="input-label">Upload PDF</label>
          <label class="upload-zone upload-zone-input">
            <span>{{ pdfFile ? pdfFile.name : '📄  Drop your PDF here — reports, guides, one-pagers · max 100MB' }}</span>
            <input class="hidden-file-input" type="file" accept="application/pdf,.pdf" @change="onPdfSelected($event)" />
          </label>
          <div class="input-hint">
            The PDF needs selectable text. Scanned documents and image-only PDFs store pictures of
            words, so there's nothing for us to read. Long documents are condensed before scripting.
          </div>

          <div v-if="pdfAnalysing" class="pdf-report">Checking the document…</div>

          <div v-else-if="pdfAnalysis" class="pdf-report">
            <div class="pdf-report-head">
              <strong>{{ pdfAnalysis.page_count }} page{{ pdfAnalysis.page_count === 1 ? '' : 's' }}</strong>
              · {{ pdfAnalysis.counts.text }} readable
              <template v-if="pdfAnalysis.counts.scanned">· {{ pdfAnalysis.counts.scanned }} scanned image{{ pdfAnalysis.counts.scanned === 1 ? '' : 's' }}<template v-if="(pdfAnalysis.vision.pages + pdfAnalysis.vision.beyond_plan) > pdfAnalysis.counts.scanned"> (≈{{ pdfAnalysis.vision.pages + pdfAnalysis.vision.beyond_plan }} page-sized sections)</template></template>
            </div>

            <!-- Over the plan's page limit: say what will be used, plainly. -->
            <div v-if="pdfAnalysis.over_limit" class="pdf-report-note">
              Your {{ pdfAnalysis.plan.name }} plan reads up to {{ pdfAnalysis.plan.page_limit }} pages,
              so the video will cover the first {{ pdfAnalysis.readable_pages }} and the rest will be skipped.
            </div>

            <!-- Scanned pages: the actual choice, and what it costs. -->
            <div v-if="pdfAnalysis.vision.pages > 0" class="pdf-choice">
              <label class="pdf-radio">
                <input type="radio" :value="false" v-model="pdfReadScanned" />
                <span v-if="pdfAnalysis.counts.text === 0">
                  <strong>Skip the scanned content</strong> — but this document has
                  nothing else, so there'd be nothing to generate from.
                </span>
                <span v-else>
                  <strong>Skip the scanned pages</strong> — free.
                  The video covers only the {{ pdfAnalysis.counts.text }} readable page{{ pdfAnalysis.counts.text === 1 ? '' : 's' }}.
                </span>
              </label>
              <label class="pdf-radio">
                <input type="radio" :value="true" v-model="pdfReadScanned" />
                <span>
                  <strong>Read them with AI</strong> — {{ pdfAnalysis.vision.credits }} credits
                  ({{ pdfAnalysis.vision.credits_per_page }} per page-sized section × {{ pdfAnalysis.vision.pages }}).
                </span>
              </label>
              <!-- Units are page-SIZED sections, not PDF pages: one very tall
                   page (e-commerce product sheets) can be dozens of sections,
                   and "16 pages exceed your limit" on a 1-page document reads
                   as a bug to the user. Say what's covered, not what's denied. -->
              <div v-if="pdfAnalysis.vision.beyond_plan" class="pdf-report-note">
                Very long document: {{ pdfAnalysis.vision.pages + pdfAnalysis.vision.beyond_plan }}
                page-sized sections of reading. We read up to {{ pdfAnalysis.plan.vision_page_limit }}
                sections per document, starting from the top.
              </div>
            </div>

            <div v-else-if="pdfAnalysis.counts.scanned && !pdfAnalysis.plan.vision_page_limit" class="pdf-report-note">
              This document has {{ pdfAnalysis.counts.scanned }} scanned page{{ pdfAnalysis.counts.scanned === 1 ? '' : 's' }} we can't read
              on the {{ pdfAnalysis.plan.name }} plan. Upgrade to include them, or continue with the readable pages.
            </div>
          </div>
        </div>

        <!-- Visual type picker — shown for all text/media source types except images (which has its own) -->
        <div v-if="wizardSourceType && wizardSourceType !== 'images' && wizardSourceType !== 'blank'" class="input-group mt">
          <div class="input-label" style="margin-bottom:8px;">Visuals</div>
          <div class="wizard-visual-tabs">
            <button
              v-for="visual in visualTypeOptions"
              :key="visual.key"
              :class="['wizard-visual-tab', globalVisualMode === visual.key ? 'active' : '']"
              type="button"
              @click="globalVisualMode = visual.key"
            >
              {{ visual.label }}
            </button>
          </div>
          <div class="wizard-visual-hint">
            {{ visualTypeOptions.find((item) => item.key === globalVisualMode)?.hint }}
          </div>
          <div v-if="globalVisualMode === 'ai_images' || globalVisualMode === 'ai_video'">
            <div class="image-ai-hint" style="margin-top:10px;">
              <span>✦</span>
              <span v-if="globalVisualMode === 'ai_video'">AI generates an image for every scene, then animates it into motion. Fewer, longer scenes keep the cost down — the video still runs the full length. Pick the visual style below.</span>
              <span v-else>AI generates a custom image for every scene. Pick the visual style below.</span>
            </div>
            <div class="ai-broll-grid" style="margin-top:10px;">
              <button
                v-for="style in aiBrollStyleOptions"
                :key="style.key"
                :class="['ai-broll-card', aiBrollStyle === style.key ? 'selected' : '']"
                :style="{ '--style-tone': style.tone }"
                type="button"
                @click="aiBrollStyle = style.key; styleTouched = true"
              >
                <span class="ai-broll-art" :style="styleSampleByKey[style.key] ? { backgroundImage: `url(${styleSampleByKey[style.key]})`, backgroundSize: 'cover', backgroundPosition: 'center 25%' } : {}"></span>
                <span class="ai-broll-label">{{ style.label }}</span>
                <span class="ai-broll-hint">{{ style.hint }}</span>
              </button>
            </div>
            <div v-if="aiBrollStyle === 'custom'" class="custom-style-panel">
              <label class="input-label-wrap">
                <span class="input-label">Custom visual style</span>
                <textarea
                  v-model="customVisualStyle"
                  class="field-input textarea"
                  rows="2"
                  maxlength="500"
                  placeholder="e.g. moody Wong Kar-wai film stills, neon-drenched alleys, slow shutter, 35mm grain"
                ></textarea>
                <div class="hint-box">This text is appended to every scene's image prompt in place of a preset descriptor. Be concrete — name the director, film stock, mood, color grade.</div>
              </label>
            </div>

            <!-- AI Video: model + honest, server-priced cost. -->
            <template v-if="globalVisualMode === 'ai_video'">
              <div class="input-label" style="margin:16px 0 8px;">Video model</div>
              <div class="anim-tier-row" role="group" aria-label="Video model">
                <button
                  v-for="t in ANIMATE_TIER_OPTIONS"
                  :key="t.key"
                  type="button"
                  :class="['anim-tier-card', animateTier === t.key ? 'selected' : '']"
                  :aria-pressed="animateTier === t.key"
                  @click="animateTier = t.key"
                >
                  <span class="anim-tier-name">{{ t.label }}</span>
                  <span class="anim-tier-sub">{{ t.sub }}</span>
                </button>
              </div>

              <!-- Pace: both keep the target length; the price of each is the server's estimate. -->
              <div class="input-label" style="margin:16px 0 8px;">Shots</div>
              <div class="anim-pace-row" role="group" aria-label="Animation pacing">
                <button v-for="pace in ['short', 'long']" :key="pace" type="button"
                  :class="['anim-tier-card', animationPacing === pace ? 'selected' : '']"
                  :aria-pressed="animationPacing === pace" @click="animationPacing = pace">
                  <span class="anim-tier-name">{{ pace === 'short' ? 'More short shots' : 'Fewer long shots' }}</span>
                  <template v-if="aiVideoEstimates[pace]">
                    <span class="anim-tier-sub">{{ aiVideoEstimates[pace].animation_clip_seconds }}s clips · about {{ aiVideoEstimates[pace].scenes_min }}–{{ aiVideoEstimates[pace].scenes_max }} scenes</span>
                    <span class="anim-tier-cost">{{ aiVideoEstimates[pace].credits_min }}–{{ aiVideoEstimates[pace].credits_max }} credits</span>
                  </template>
                  <span v-else class="anim-tier-sub">{{ aiVideoEstimateLoading ? 'Working out the cost…' : 'Estimate unavailable' }}</span>
                </button>
              </div>
              <p class="wiz-note">Both keep the same video length. Narration that outlasts a clip holds its last frame.</p>
              <button v-if="!aiVideoEstimateLoading && !aiVideoEstimate" type="button" class="btn btn-ghost" @click="refreshAiVideoEstimate">Retry estimate</button>
              <div v-if="aiVideoEstimate && !aiVideoEstimate.can_afford" class="anim-cost-line anim-cost-short">
                You're {{ aiVideoEstimate.shortage }} credits short for this.
              </div>
              <div v-if="Number(durationTargetSeconds) >= 120" class="anim-cost-warn">
                Longer videos need more footage. Review the estimate for your selected model and pacing before generating.
                Consider 60–90s, or AI Images with animation added to key scenes in the editor.
              </div>
            </template>
          </div>
          <div v-else-if="globalVisualMode === 'waveform'">
            <div class="image-ai-hint" style="margin-top:10px;">
              <span>🌊</span>
              <span>Pick the audiogram design — you can still refine it in the editor.</span>
            </div>

            <!-- Same picker as the editor's Audiogram panel: identical markup,
                 classes and CSS, so the two surfaces cannot drift apart. -->
            <div class="input-label" style="margin:12px 0 6px;">Design</div>
            <div class="ag-style-grid">
              <button
                v-for="st in AUDIOGRAM_STYLES" :key="st.key"
                :class="['ag-style-opt', audiogramStyle === st.key ? 'selected' : '']"
                type="button"
                @click="audiogramStyle = st.key"
              >
                <div class="ag-style-mini" :style="audiogramBgStyle">
                  <template v-if="st.key === 'bars'">
                    <span v-for="(h, i) in [0.4,0.7,0.55,0.9,0.6,0.8,0.45]" :key="i" class="ag-mini-bar" :style="{ height: `${h*100}%`, background: audiogramColor }"></span>
                  </template>
                  <template v-else-if="st.key === 'mirror'">
                    <span v-for="(h, i) in [0.4,0.7,0.55,0.9,0.6,0.8,0.45]" :key="i" class="ag-mini-bar ag-mini-mirror" :style="{ height: `${h*100}%`, background: audiogramColor }"></span>
                  </template>
                  <template v-else-if="st.key === 'circle'">
                    <svg viewBox="0 0 40 40" width="38" height="38" style="overflow:visible">
                      <g transform="translate(20,20)">
                        <line v-for="(h, i) in [0.5,0.8,0.6,0.9,0.55,0.75,0.65,0.85]" :key="i" :transform="`rotate(${i*45})`" x1="0" y1="7" :x2="0" :y2="`${7+h*10}`" :stroke="audiogramColor" stroke-width="2.5" stroke-linecap="round" />
                      </g>
                    </svg>
                  </template>
                  <template v-else-if="st.key === 'minimal'">
                    <span v-for="(h, i) in [0.3,0.5,0.4,0.7,0.5,0.6,0.35,0.55,0.45,0.65]" :key="i" class="ag-mini-minimal" :style="{ height: `${h*100}%`, background: audiogramColor }"></span>
                  </template>
                </div>
                <div class="ag-style-label">{{ st.label }}</div>
              </button>
            </div>

            <div class="input-label" style="margin:12px 0 6px;">Color</div>
            <div class="ag-colors">
              <button
                v-for="c in AUDIOGRAM_COLORS" :key="c"
                :class="['ag-color-swatch', audiogramColor === c ? 'selected' : '']"
                :style="{ background: c }"
                type="button"
                :title="c"
                @click="audiogramColor = c"
              ></button>
              <label class="ag-color-custom" title="Custom color">
                <input type="color" :value="audiogramColor" @input="e => { audiogramColor = e.target.value }" />
                <span class="ag-color-custom-icon">＋</span>
              </label>
            </div>

            <div class="input-label" style="margin:12px 0 6px;">Background</div>
            <div class="ag-bg-row">
              <button
                v-for="bg in AUDIOGRAM_BACKGROUNDS" :key="bg.key"
                :class="['ag-bg-opt', audiogramBg === bg.key ? 'selected' : '']"
                :style="{ background: bg.css }"
                type="button"
                @click="audiogramBg = bg.key"
              >{{ bg.label }}</button>
            </div>
          </div>
          <div v-else-if="globalVisualMode === 'stock_images'" class="image-ai-hint" style="margin-top:10px;">
            <span>🖼️</span>
            <span>WyvStudio will source still-image visuals scene by scene instead of video clips.</span>
          </div>
        </div>

        <div class="wiz-pair mt">
          <div>
            <div class="input-label" style="margin-bottom:8px;">Format</div>
            <div class="format-chips">
              <div v-for="r in ['9:16','1:1','16:9']" :key="r" :class="['format-chip', aspectRatio === r ? 'active' : '']" @click="aspectRatio = r"><svg width="13" height="13" viewBox="0 0 18 18" class="aspect-ico" aria-hidden="true"><rect :x="aspectIcon(r).x" :y="aspectIcon(r).y" :width="aspectIcon(r).w" :height="aspectIcon(r).h" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>{{ r }}</div>
            </div>
          </div>
          <div>
            <div class="input-label" style="margin-bottom:8px;">Target length</div>
            <div class="format-chips">
              <div
                v-for="option in durationOptions"
                :key="option.value"
                :class="['format-chip', durationTargetSeconds === option.value ? 'active' : '']"
                @click="durationTargetSeconds = option.value"
              >
                {{ option.label }}
              </div>
            </div>
          </div>
        </div>
        <div v-if="lengthNote" class="anim-cost-warn">{{ lengthNote }}</div>

        <label v-if="wizardSourceType !== 'blank'" class="review-script-toggle mt" for="wiz-review-script">
          <input id="wiz-review-script" v-model="reviewScript" type="checkbox" />
          <span>Let me review the script before pictures and voice are made</span>
        </label>

        <!-- Everything else, folded and summed up in one line. -->
        <div :class="['wiz-more', moreOptionsOpen ? 'open' : '']">
          <button type="button" class="wiz-more-head" :aria-expanded="moreOptionsOpen" @click="moreOptionsOpen = !moreOptionsOpen">
            <b>More options</b>
            <span class="wiz-more-sum">{{ moreOptionsSummary }}</span>
            <span class="wiz-more-caret" aria-hidden="true">▾</span>
          </button>
          <div v-if="moreOptionsOpen" class="wiz-more-body">
          <div v-if="selectedNiche" class="niche-preset-summary">
            <div v-if="selectedNiche.default_visual_style" class="preset-pill">
              <div class="preset-pill-label">Visual</div>
              <div class="preset-pill-val">{{ selectedNiche.default_visual_style }}</div>
            </div>
            <div v-if="selectedNiche.default_voice_tone" class="preset-pill">
              <div class="preset-pill-label">Voice</div>
              <div class="preset-pill-val">{{ selectedNiche.default_voice_tone }}</div>
            </div>
            <div v-if="selectedNiche.default_caption_preset_name" class="preset-pill">
              <div class="preset-pill-label">Captions</div>
              <div class="preset-pill-val">{{ selectedNiche.default_caption_preset_name }}</div>
            </div>
            <div v-if="selectedNiche.default_music_mood" class="preset-pill">
              <div class="preset-pill-label">Music</div>
              <div class="preset-pill-val">{{ selectedNiche.default_music_mood }}</div>
            </div>
          </div>
          <!-- Character (optional) — applies to every scene generated by this project. -->
          <div class="wiz-picker-block">
            <div class="wiz-picker-header">
              <span class="wiz-picker-label">Character <span class="wiz-picker-hint">optional</span></span>
              <a href="/characters" target="_blank" rel="noopener" class="wiz-picker-manage">Manage →</a>
            </div>
            <div v-if="characters.length === 0" class="character-picker-empty">
              <span>No characters yet.</span>
              <a href="/characters" target="_blank" rel="noopener">Create one</a>
              <span>to have an on-screen spokesperson, narrator, or host across every video you generate.</span>
            </div>
            <div v-else class="picker-wrap">
              <button type="button" class="picker-trigger" @click="characterPickerOpen = !characterPickerOpen">
                <img v-if="selectedCharacter?.reference_asset?.thumbnail_url" :src="selectedCharacter.reference_asset.thumbnail_url" class="picker-trigger-thumb" alt="" />
                <span v-else class="picker-trigger-glyph">{{ selectedCharacter ? '👤' : '∅' }}</span>
                <span class="picker-trigger-label">{{ selectedCharacter?.name ?? 'No character' }}</span>
                <span class="picker-trigger-caret">▾</span>
              </button>
              <div v-if="characterPickerOpen" class="picker-panel">
                <div :class="['picker-row', selectedCharacterId === '' ? 'selected' : '']" @click="selectedCharacterId = ''; characterPickerOpen = false">
                  <span class="picker-row-glyph">∅</span>
                  <div class="picker-row-text">
                    <div class="picker-row-name">No character</div>
                    <div class="picker-row-desc">Scenes won't include a recurring on-screen subject.</div>
                  </div>
                  <span v-if="selectedCharacterId === ''" class="picker-row-check">✓</span>
                </div>
                <div v-for="c in characters" :key="c.id"
                  :class="['picker-row', String(selectedCharacterId) === String(c.id) ? 'selected' : '']"
                  @click="selectedCharacterId = c.id; characterPickerOpen = false">
                  <img v-if="c.reference_asset?.thumbnail_url" :src="c.reference_asset.thumbnail_url" :alt="c.name" class="picker-row-thumb" />
                  <span v-else class="picker-row-glyph">👤</span>
                  <div class="picker-row-text">
                    <div class="picker-row-name">{{ c.name }}</div>
                    <div v-if="c.description" class="picker-row-desc">{{ c.description }}</div>
                  </div>
                  <span v-if="String(selectedCharacterId) === String(c.id)" class="picker-row-check">✓</span>
                </div>
              </div>
            </div>
          </div>

          <!-- Voice (optional) — stamped onto every scene's voice_settings. -->
          <div class="wiz-picker-block">
            <div class="wiz-picker-header">
              <span class="wiz-picker-label">Voice <span class="wiz-picker-hint">optional</span></span>
            </div>
            <div class="picker-wrap">
              <button type="button" class="picker-trigger" @click="voicePickerOpen = !voicePickerOpen">
                <span class="picker-trigger-glyph">🎙</span>
                <span class="picker-trigger-label">{{ selectedWizardVoice?.name ?? 'Default' }}</span>
                <span class="picker-trigger-sub">{{ selectedWizardVoice?.gender_label ?? 'neutral' }}</span>
                <span class="picker-trigger-caret">▾</span>
              </button>
              <div v-if="voicePickerOpen" class="picker-panel">
                <div v-for="v in wizardVoices" :key="v.provider_voice_key"
                  :class="['picker-row', selectedWizardVoiceKey === v.provider_voice_key ? 'selected' : '']"
                  @click="selectedWizardVoiceKey = v.provider_voice_key; voiceTouched = true; wizardVoicePrompt = ''; voicePickerOpen = false">
                  <span class="picker-row-glyph">🎙</span>
                  <div class="picker-row-text">
                    <div class="picker-row-name">{{ v.name }}</div>
                    <div class="picker-row-desc">{{ v.gender_label || 'neutral' }}{{ v.description ? ' · ' + v.description : '' }}</div>
                  </div>
                  <span v-if="selectedWizardVoiceKey === v.provider_voice_key" class="picker-row-check">✓</span>
                </div>
              </div>
            </div>
          </div>
            <div class="settings-2col mt">
              <label class="input-label-wrap">
                <span class="input-label">Channel</span>
                <select v-model="channelId" class="field-input">
                  <option value="">No channel</option>
                  <option v-for="ch in channels" :key="ch.id" :value="String(ch.id)">{{ ch.name }}</option>
                </select>
              </label>
              <label class="input-label-wrap">
                <span class="input-label">Language</span>
                <select v-model="languageSelections[0]" class="field-input">
                  <option v-for="lang in LANGUAGES" :key="lang.value" :value="lang.value">{{ lang.label }}</option>
                </select>
              </label>
            </div>
            <label v-if="wizardSourceType !== 'blank'" class="input-label-wrap mt">
              <span class="input-label">Title <span class="input-optional">· optional</span></span>
              <input v-model="title" class="field-input" type="text" placeholder="We'll name it from the topic" />
            </label>
          </div>
        </div>

        <div v-if="wizardCreateError" class="modal-error mt">{{ wizardCreateError }}</div>

        <div class="modal-actions">
          <div v-if="creditEstimate" :class="['credit-estimate', !canAffordEstimate ? 'credit-estimate-warn' : '']">
            <span class="credit-est-range">{{ creditEstimate.min }}–{{ creditEstimate.max }} credits<template v-if="(creditEstimate.videos || 1) > 1"> for {{ creditEstimate.videos }} videos</template></span>
            <span v-if="creditBalance !== null" class="credit-est-balance">
              Balance {{ creditBalance.toLocaleString() }}<span v-if="!canAffordEstimate" style="color:#f87171"> · not enough</span>
            </span>
          </div>
          <button v-if="wizardSourceType !== 'blank'" class="btn btn-ghost" type="button" @click="wizardBack">← Back</button>
          <button
            v-if="!canAffordEstimate && wizardSourceType !== 'blank'"
            class="btn btn-primary"
            type="button"
            @click="router.push({ name: 'settings', query: { section: 'billing' } }); close()"
          >Top up credits →</button>
          <button
            v-else
            class="btn btn-primary"
            type="button"
            :disabled="wizardCreateState === 'loading' || pdfCheckPending || pdfDoomed || (globalVisualMode === 'ai_video' && (aiVideoEstimateLoading || !aiVideoEstimate))"
            @click="submitWizardProject"
          >
            {{ wizardCreateState === 'loading'
              ? (wizardSourceType === 'blank' ? 'Creating…' : '✦ Generating…')
              : pdfCheckPending ? 'Checking your PDF…'
              : pdfDoomed ? 'Nothing to generate from'
              : (wizardSourceType === 'blank' ? 'Create Project →' : '✦ Generate Video') }}
          </button>
        </div>
      </div>

    </div>
  </div>
</template>

<style scoped>
.modal-overlay { position: fixed; inset: 0; z-index: 180; background: rgba(0,0,0,0.68); display: flex; align-items: center; justify-content: center; padding: 16px; }
.modal { width: min(680px,calc(100vw - 32px)); max-height: 86vh; overflow-y: auto; background: var(--color-bg-panel); border: 1px solid var(--color-border); border-radius: 12px; padding: 28px; box-shadow: 0 30px 80px rgba(0,0,0,0.5); }
/* Compact: one column wide, the head (close + steps) pinned at the top and Back / Next pinned at the bottom, so the
   way on is always in view however long the step. Only the path picker keeps the wide card. */
.wizard-modal { width: min(620px,calc(100vw - 32px)); max-height: min(780px, 90vh); padding: 0 24px; }
.wizard-modal--wide { width: min(860px,calc(100vw - 32px)); }
/* One-shot: the prompt box carries a row of setting pills, so it gets more room. */
.wizard-modal--mid { width: min(760px,calc(100vw - 32px)); }
.wizard-head { position: sticky; top: 0; z-index: 6; margin: 0 -24px 6px; padding: 14px 60px 0 24px; min-height: 52px; background: var(--color-bg-panel); }
.wizard-head:has(.wizard-steps) { padding-bottom: 14px; margin-bottom: 18px; border-bottom: 1px solid var(--color-border); }
.modal-title { font-size: 20px; font-weight: 700; color: var(--color-text-primary); }
.wizard-modal { position: relative; }
.wizard-close {
  position: absolute; top: 14px; right: 16px; z-index: 5;
  width: 32px; height: 32px; line-height: 1; font-size: 15px;
  display: flex; align-items: center; justify-content: center;
  background: transparent; border: 1px solid transparent; border-radius: 8px;
  color: var(--text-secondary); cursor: pointer; transition: 0.15s;
}
.wizard-close:hover { background: var(--color-surface-2, rgba(255,255,255,0.06)); color: var(--color-text-primary); }
.modal-subtitle { margin-top: 4px; margin-bottom: 16px; font-size: 13px; color: var(--color-text-muted); }
.modal-actions { position: sticky; bottom: 0; z-index: 6; margin: 20px -24px 0; padding: 12px 24px; background: var(--color-bg-panel); border-top: 1px solid var(--color-border); display: flex; justify-content: flex-end; align-items: center; gap: 10px; }
.wiz-discard { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-top: 10px; padding: 8px 10px; border-radius: 8px; border: 1px solid rgba(248,113,113,.3); background: rgba(248,113,113,.08); font-size: 13px; color: var(--color-text-primary); }
.wiz-discard span { margin-right: auto; }
.wiz-discard .danger-btn { color: #ff6b6b; }
.modal-actions .credit-estimate { margin: 0 auto 0 0; padding: 0; border: 0; background: none; display: grid; gap: 1px; }
.modal-actions .credit-estimate-warn .credit-est-range { color: #f87171; }
.wiz-pair { display: grid; grid-template-columns: auto minmax(0, 1fr); gap: 18px; }
.wiz-pair .format-chips { flex-wrap: wrap; }
.wiz-more { margin-top: 14px; border: 1px solid var(--color-border); border-radius: 10px; background: var(--color-bg-elevated); }
.wiz-more-head { width: 100%; display: flex; align-items: center; gap: 10px; padding: 11px 14px; background: none; border: 0; color: var(--color-text-primary); font: inherit; font-size: 13px; text-align: left; cursor: pointer; }
.wiz-more-sum { flex: 1; min-width: 0; color: var(--color-text-muted); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.wiz-more-caret { color: var(--color-text-muted); transition: transform .15s; }
.wiz-more.open .wiz-more-caret { transform: rotate(180deg); }
.wiz-more-body { padding: 12px 14px 14px; border-top: 1px solid var(--color-border); }
.modal-actions .discard-warn { margin-right: auto; align-self: center; font-size: 13px; color: var(--text-secondary); }
.modal-actions .danger-btn { color: #ff6b6b; }
.modal-error { padding: 10px 12px; border-radius: 8px; border: 1px solid rgba(248,113,113,0.25); color: #f87171; font-size: 12px; background: rgba(248,113,113,0.1); }
.credit-estimate { display: flex; align-items: center; gap: 8px; margin-top: 14px; padding: 9px 12px; border-radius: 7px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); font-size: 12px; flex-wrap: wrap; }
.credit-estimate-warn { border-color: rgba(248,113,113,.25); background: rgba(248,113,113,.06); }
.credit-est-label { color: var(--color-text-muted); }
.credit-est-range { font-weight: 600; color: var(--color-text-primary); }
.credit-est-balance { color: var(--color-text-muted); }

.btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; padding: 7px 16px; border-radius: 6px; cursor: pointer; transition: 0.2s ease; font-size: 13px; font-weight: 500; border: 1px solid transparent; }
.btn-primary { background: var(--color-accent); color: #fff; }
.btn-primary:disabled { opacity: 0.6; cursor: default; }
.btn-ghost { color: var(--color-text-secondary); background: transparent; border-color: var(--color-border); }
.btn-ghost:hover { border-color: var(--color-border-active); color: var(--color-text-primary); }

.wizard-steps { display: flex; align-items: center; gap: 0; }
.wizard-step { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--color-text-muted); }
.wizard-step-num { width: 24px; height: 24px; border-radius: 50%; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-muted); font-size: 11px; font-weight: 700; font-family: "Space Mono", monospace; display: flex; align-items: center; justify-content: center; flex-shrink: 0; transition: all 0.2s; }
.wizard-step.active .wizard-step-num { background: var(--color-accent); border-color: var(--color-accent); color: #fff; }
.wizard-step.active { color: var(--color-text-primary); }
.wizard-step.done .wizard-step-num { background: rgba(52,211,153,0.15); border-color: rgba(52,211,153,0.4); color: #34d399; }
.wizard-connector { width: 32px; height: 1px; background: var(--color-border); margin: 0 4px; flex-shrink: 0; }
.wizard-connector.done { background: rgba(52,211,153,0.35); }

.section-title { font-size: 18px; font-weight: 600; color: var(--color-text-primary); }
.section-subtitle { margin-top: 4px; margin-bottom: 20px; font-size: 13px; color: var(--color-text-muted); }

/* Step 0 — path picker. Two big cards, one orange-accented for the
   recommended Generate path. */
.path-picker-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 14px; margin: 20px 0 8px; }
.path-picker-grid-3 { grid-template-columns: repeat(3, 1fr); }
@media(max-width: 900px) { .path-picker-grid-3 { grid-template-columns: repeat(2, 1fr); } }
.path-card { position: relative; display: flex; flex-direction: column; padding: 26px 22px; border-radius: 12px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); cursor: pointer; transition: border-color 0.18s, background 0.18s, transform 0.18s; min-height: 220px; }
.path-card:hover { border-color: rgba(255,107,53,0.45); transform: translateY(-2px); }
.path-card-featured { border-color: rgba(255,107,53,0.35); background: linear-gradient(180deg, rgba(255,107,53,0.06), transparent 60%); }
.path-card-featured:hover { border-color: rgba(255,107,53,0.7); }
.path-card-badge { position: absolute; top: 12px; right: 12px; font-size: 10px; font-weight: 600; padding: 3px 9px; border-radius: 999px; background: var(--color-accent); color: #fff; text-transform: uppercase; letter-spacing: 0.4px; }
.path-card-icon { font-size: 30px; line-height: 1; margin-bottom: 14px; }
.path-card-title { font-size: 18px; font-weight: 700; color: var(--color-text); margin-bottom: 8px; letter-spacing: -0.3px; }
.path-card-desc { font-size: 13px; color: var(--color-text-muted); line-height: 1.6; flex: 1; }
.path-card-tags { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 16px; }
.path-card-tag { font-size: 10.5px; color: var(--color-text-muted); background: rgba(255,255,255,0.04); border: 1px solid var(--color-border); padding: 3px 9px; border-radius: 999px; font-family: "Space Mono", monospace; letter-spacing: 0.3px; }
@media(max-width: 640px) { .path-picker-grid { grid-template-columns: 1fr; } .path-card { min-height: auto; } }

.niche-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-bottom: 4px; }
.niche-card { position: relative; display: flex; flex-direction: column; align-items: flex-start; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); cursor: pointer; text-align: left; transition: border-color 0.2s, background 0.2s, transform 0.2s; overflow: hidden; }
.niche-card::before { content: ""; position: absolute; inset: 0; background: linear-gradient(135deg, rgba(255,107,53,0.08), transparent 70%); opacity: 0; transition: opacity 0.2s; }
.niche-card:hover { border-color: rgba(255,107,53,0.4); transform: translateY(-1px); }
.niche-card:hover::before { opacity: 1; }
.niche-card.selected { border-color: var(--color-accent); background: rgba(255,107,53,0.08); }
.custom-niche-card { border-style: dashed; }
.niche-selected-check { display: none; position: absolute; top: 10px; right: 10px; width: 18px; height: 18px; border-radius: 50%; background: var(--color-accent); color: #fff; font-size: 10px; font-weight: 700; align-items: center; justify-content: center; z-index: 1; }
.niche-card.selected .niche-selected-check { display: flex; }
.niche-emoji { position: relative; z-index: 1; font-size: 18px; line-height: 1; margin-bottom: 6px; }
.niche-name { position: relative; z-index: 1; font-size: 13px; font-weight: 600; color: var(--color-text-primary); line-height: 1.2; margin-bottom: 3px; }
.niche-desc { position: relative; z-index: 1; font-size: 11px; color: var(--color-text-muted); line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.niche-tags { display: none; }
.niche-tag { padding: 2px 6px; border-radius: 3px; font-size: 10px; font-weight: 500; background: var(--color-bg-card); border: 1px solid var(--color-border); color: var(--color-text-muted); }

.niche-preset-banner { display: flex; align-items: center; gap: 10px; padding: 10px 14px; border-radius: 8px; background: rgba(255,107,53,0.06); border: 1px solid rgba(255,107,53,0.2); margin-bottom: 18px; font-size: 12px; color: var(--color-text-secondary); }
.niche-preset-banner strong { color: var(--color-text-primary); }

/* ── Recurring character picker (Step 3) ──────────────────────────────── */
.character-picker { margin-bottom: 18px; padding: 14px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); }
.character-picker-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; }
.character-picker-label { font-size: 12px; font-weight: 600; color: var(--color-text-primary); }
.character-picker-hint { font-size: 10px; font-weight: 500; color: var(--color-text-muted); margin-left: 6px; font-family: "Space Mono", monospace; letter-spacing: 0.05em; }
.character-picker-manage { font-size: 11px; color: var(--color-accent); text-decoration: none; }
.character-picker-manage:hover { text-decoration: underline; }
.character-picker-empty { font-size: 12px; color: var(--color-text-muted); line-height: 1.55; }
.character-picker-empty a { color: var(--color-accent); text-decoration: none; margin: 0 4px; font-weight: 600; }
.character-picker-empty a:hover { text-decoration: underline; }
.character-chip-row { display: flex; flex-wrap: wrap; gap: 8px; }
.character-chip { display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px 6px 6px; border-radius: 999px; border: 1px solid var(--color-border); background: var(--color-bg-card); cursor: pointer; transition: 0.15s ease; font-family: inherit; }
.character-chip:hover { border-color: rgba(255,107,53,0.35); }
.character-chip.selected { border-color: var(--color-accent); background: rgba(255,107,53,0.1); }
.character-chip-thumb { width: 28px; height: 28px; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
.character-chip-none { width: 28px; height: 28px; border-radius: 50%; background: var(--color-bg-elevated); display: flex; align-items: center; justify-content: center; font-size: 13px; color: var(--color-text-muted); flex-shrink: 0; }
.character-chip-name { font-size: 12px; font-weight: 500; color: var(--color-text-primary); }
.character-picker-active { margin-top: 10px; padding: 8px 12px; border-radius: 6px; background: rgba(255,107,53,0.06); border: 1px solid rgba(255,107,53,0.2); font-size: 11px; color: var(--color-text-secondary); line-height: 1.55; }
.character-picker-active strong { color: var(--color-accent); }

.source-type-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-bottom: 4px; }
.source-type-opt { display: grid; grid-template-columns: 26px minmax(0, 1fr); column-gap: 8px; align-items: center; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); cursor: pointer; text-align: left; transition: 0.15s ease; }
.source-type-opt:hover { border-color: rgba(255,107,53,0.35); }
.source-type-opt.selected { border-color: var(--color-accent); background: rgba(255,107,53,0.08); }
.source-type-ico { grid-row: 1 / 3; font-size: 18px; display: block; text-align: center; }
.source-type-name { font-size: 12px; font-weight: 600; color: var(--color-text-primary); }
.source-type-hint { font-size: 11px; color: var(--color-text-muted); margin-top: 2px; }

.niche-preset-summary { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 16px; }
.preset-pill { padding: 8px 10px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); min-width: 0; text-align: center; }
.preset-pill-label { font-size: 10px; color: var(--color-text-muted); margin-bottom: 2px; }
.preset-pill-val { font-size: 11px; font-weight: 500; color: var(--color-text-primary); text-transform: capitalize; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

.custom-niche-panel { padding: 14px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); margin-bottom: 18px; }
.custom-niche-header { display: flex; gap: 10px; align-items: flex-start; }
.custom-niche-title { font-size: 13px; font-weight: 600; color: var(--color-text-primary); }
.custom-niche-copy { margin-top: 2px; font-size: 12px; color: var(--color-text-muted); line-height: 1.5; }

.blank-canvas-notice { display: flex; align-items: flex-start; gap: 14px; padding: 18px 16px; border-radius: 10px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); margin-bottom: 4px; }
.blank-canvas-icon { font-size: 24px; flex-shrink: 0; margin-top: 1px; }
.blank-canvas-title { font-size: 14px; font-weight: 600; color: var(--color-text-primary); margin-bottom: 4px; }
.blank-canvas-text { font-size: 12px; color: var(--color-text-muted); line-height: 1.55; }

.settings-2col { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.field-input { width: 100%; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-primary); padding: 9px 12px; font-size: 13px; }
.textarea { min-height: 90px; resize: vertical; }
.input-group { margin-top: 16px; }
.input-label { font-size: 12px; color: var(--color-text-secondary); margin-bottom: 6px; display: block; }
.input-label-wrap { display: grid; gap: 6px; }
.hint-box { margin-top: 8px; padding: 9px 10px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-muted); font-size: 12px; line-height: 1.5; }
.mt { margin-top: 14px; }

.aspect-ico { display: inline-block; vertical-align: -2px; margin-right: 5px; opacity: 0.85; }
.format-chips { display: flex; gap: 8px; }
.format-chip { padding: 6px 14px; border-radius: 6px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-muted); font-size: 12px; font-weight: 500; cursor: pointer; transition: 0.15s; }
.format-chip:hover { border-color: rgba(255,107,53,0.35); color: var(--color-text-secondary); }
.format-chip.active { border-color: var(--color-accent); background: rgba(255,107,53,0.1); color: var(--color-accent); }

.input-optional { color: var(--color-text-muted); font-weight: 400; }
.pdf-report { margin-top: 12px; padding: 12px 14px; border: 1px solid var(--color-border); border-radius: 8px; background: var(--color-bg-elevated); font-size: 12px; line-height: 1.55; }
.pdf-report-head { color: var(--color-text-primary); margin-bottom: 6px; }
.pdf-report-note { color: var(--color-text-muted); margin-top: 8px; }
.pdf-choice { display: flex; flex-direction: column; gap: 8px; margin-top: 10px; }
.pdf-radio { display: flex; gap: 8px; align-items: flex-start; cursor: pointer; color: var(--color-text-muted); }
.pdf-radio input { margin-top: 3px; flex-shrink: 0; }
.pdf-radio strong { color: var(--color-text-primary); font-weight: 600; }
.input-hint { margin-top: 8px; font-size: 11px; line-height: 1.5; color: var(--color-text-muted); }
.script-edit-toggle { display: flex; align-items: flex-start; gap: 8px; margin-top: 10px; font-size: 12.5px; color: var(--color-text-secondary); cursor: pointer; }
.script-edit-toggle input { margin-top: 2px; accent-color: var(--color-accent); }
.script-edit-hint { color: var(--color-text-muted); }
.niche-select { position: relative; }
.niche-select-trigger { width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 8px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-primary); padding: 9px 12px; font-size: 13px; cursor: pointer; font-family: inherit; text-align: left; }
.niche-select-trigger:hover { border-color: rgba(255,107,53,0.35); }
.niche-select-value { flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.niche-select-placeholder { color: var(--color-text-muted); }
.niche-select-backdrop { position: fixed; inset: 0; z-index: 20; }
.niche-select-menu { position: absolute; top: calc(100% + 6px); left: 0; right: 0; max-height: 240px; overflow-y: auto; background: var(--color-bg-panel); border: 1px solid var(--color-border); border-radius: 8px; padding: 4px; box-shadow: 0 8px 24px rgba(0,0,0,0.4); z-index: 30; }
.niche-select-option { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 10px; border: none; background: transparent; color: var(--color-text-primary); font-size: 12.5px; cursor: pointer; border-radius: 6px; width: 100%; text-align: left; font-family: inherit; }
.niche-select-option:hover { background: var(--color-bg-elevated); }
.niche-select-option.selected { color: var(--color-accent); }
.niche-select-check { color: var(--color-accent); }

/* Toggle row used in step-4 one-shot form (animate switch). Label left, pill right. */
.toggle-row { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 12px 14px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); cursor: pointer; }
.toggle-row > div:first-child { flex: 1; min-width: 0; }
.label-main { font-size: 13px; font-weight: 600; color: var(--color-text-primary); margin-bottom: 3px; }
.label-hint { font-size: 11.5px; color: var(--color-text-muted); line-height: 1.5; }
.toggle { flex-shrink: 0; width: 38px; height: 22px; border-radius: 999px; background: var(--color-bg-card); border: 1px solid var(--color-border); position: relative; transition: background 0.18s, border-color 0.18s; }
.toggle::after { content: ""; position: absolute; top: 2px; left: 2px; width: 16px; height: 16px; border-radius: 50%; background: var(--color-text-muted); transition: transform 0.18s, background 0.18s; }
.toggle.on { background: rgba(255,107,53,0.25); border-color: var(--color-accent); }
.toggle.on::after { transform: translateX(16px); background: var(--color-accent); }

.upload-zone { border: 1px dashed var(--color-border); border-radius: 8px; padding: 20px 16px; color: var(--color-text-muted); font-size: 13px; text-align: center; background: var(--color-bg-card); }
.upload-zone-input { display: block; cursor: pointer; transition: 0.15s ease; }
.upload-zone-input:hover { border-color: rgba(255,107,53,0.35); color: var(--color-text-secondary); }
.hidden-file-input { display: none; }

/* Model picker grid — image-gen + animation tiers in one-shot. */
.model-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 8px; }
.model-card { padding: 11px 12px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); cursor: pointer; transition: 0.15s; }
.model-card:hover:not(.disabled) { border-color: rgba(255,107,53,0.35); transform: translateY(-1px); }
.model-card.selected { border-color: var(--color-accent); background: rgba(255,107,53,0.08); }
.model-card.disabled { opacity: 0.45; cursor: not-allowed; }
.model-card-name { font-size: 13px; font-weight: 600; color: var(--color-text-primary); margin-bottom: 2px; }
.model-card-sub { font-size: 10.5px; color: var(--color-text-muted); line-height: 1.4; min-height: 28px; }
.model-card-foot { display: flex; justify-content: space-between; margin-top: 6px; font-size: 10px; font-family: "Space Mono", monospace; }
.model-card-cost { color: var(--color-accent); font-weight: 600; }
.model-card-render { color: var(--color-text-muted); }

/* ── Claude-style composer for one-shot step ───────────────────────
   Single rounded container with: optional reference-chip strip,
   textarea body, and footer toolbar with + (add refs), aspect, animate,
   submit. Tries to feel like a chat input — one thing to focus on. */
.composer { border: 1px solid var(--color-border); border-radius: 14px; background: var(--color-bg-elevated); padding: 10px 12px 8px; transition: border-color 0.18s; }
.composer:focus-within { border-color: rgba(255,107,53,0.45); }

.composer-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
.ref-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 4px 3px 4px; border-radius: 999px; border: 1px solid var(--color-border); background: var(--color-bg-card); font-size: 11.5px; max-width: 180px; }
.ref-chip-thumb { width: 20px; height: 20px; border-radius: 50%; object-fit: cover; flex-shrink: 0; }
.ref-chip-glyph { width: 20px; height: 20px; border-radius: 50%; background: var(--color-bg-elevated); display: flex; align-items: center; justify-content: center; font-size: 11px; flex-shrink: 0; }
.ref-chip-label { color: var(--color-text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.ref-chip-remove { background: none; border: none; color: var(--color-text-muted); cursor: pointer; padding: 0 4px; font-size: 14px; line-height: 1; }
.ref-chip-remove:hover { color: var(--color-text-primary); }
.ref-chip--uploading { opacity: 0.85; border-style: dashed; }
.ref-chip-thumb-wrap { position: relative; width: 20px; height: 20px; flex-shrink: 0; }
.ref-chip-thumb-wrap .ref-chip-thumb { width: 20px; height: 20px; opacity: 0.55; }
.ref-chip-spinner { width: 12px; height: 12px; margin-left: 2px; border: 2px solid var(--color-border); border-top-color: var(--color-accent, #ff6b35); border-radius: 50%; flex-shrink: 0; animation: ref-chip-spin 0.7s linear infinite; }
.ref-chip-spinner--overlay { position: absolute; inset: 0; margin: auto; width: 10px; height: 10px; border-width: 2px; }
@keyframes ref-chip-spin { to { transform: rotate(360deg); } }
.ref-chip-count { font-size: 10.5px; color: var(--color-text-muted); font-family: "Space Mono", monospace; align-self: center; padding: 0 2px; }
.composer-add-hint { font-style: normal; font-size: 10.5px; color: var(--color-text-muted); margin-left: 4px; }

.composer-textarea { width: 100%; border: none; background: transparent; color: var(--color-text-primary); font-size: 14px; line-height: 1.5; resize: none; outline: none; padding: 4px 2px; font-family: inherit; }
.composer-textarea::placeholder { color: var(--color-text-muted); }

.composer-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-top: 6px; padding-top: 6px; border-top: 1px solid rgba(255,255,255,0.04); }
.composer-tools-left { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.composer-tools-right { display: flex; align-items: center; gap: 8px; }
.composer-count { font-size: 11px; color: var(--color-text-muted); font-family: "Space Mono", monospace; }

.composer-add { position: relative; }
.composer-add-btn { width: 28px; height: 28px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-card); color: var(--color-text-primary); font-size: 16px; font-weight: 600; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.15s; }
.composer-add-btn:hover:not(:disabled) { border-color: rgba(255,107,53,0.4); }
.composer-add-btn:disabled { opacity: 0.4; cursor: not-allowed; }
.composer-add-menu { position: absolute; bottom: calc(100% + 6px); left: 0; min-width: 180px; background: var(--color-bg-panel); border: 1px solid var(--color-border); border-radius: 8px; padding: 4px; box-shadow: 0 8px 24px rgba(0,0,0,0.4); z-index: 10;  max-height: min(220px, 40vh); overflow-y: auto; }
.composer-add-item { display: flex; align-items: center; gap: 8px; padding: 8px 10px; border: none; background: transparent; color: var(--color-text-primary); font-size: 12.5px; cursor: pointer; border-radius: 6px; width: 100%; text-align: left; font-family: inherit; }
.composer-add-item:hover { background: var(--color-bg-elevated); }
.composer-add-item--empty { color: var(--color-text-muted); cursor: default; }
.composer-add-item--empty:hover { background: transparent; }

.composer-pill-wrap { position: relative; }
.composer-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 9px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-card); color: var(--color-text-secondary); font-size: 11.5px; cursor: pointer; transition: 0.15s; font-family: inherit; }
.composer-pill:hover { border-color: rgba(255,107,53,0.4); color: var(--color-text-primary); }
.composer-pill-caret { font-size: 9px; opacity: 0.6; }
.composer-pill-menu { position: absolute; bottom: calc(100% + 6px); left: 0; min-width: 140px; background: var(--color-bg-panel); border: 1px solid var(--color-border); border-radius: 8px; padding: 4px; box-shadow: 0 8px 24px rgba(0,0,0,0.4); z-index: 10;  max-height: min(220px, 40vh); overflow-y: auto; }
.composer-pill-menu--wide { min-width: 220px; }
.composer-pill-option { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 10px; border: none; background: transparent; color: var(--color-text-primary); font-size: 12.5px; cursor: pointer; border-radius: 6px; width: 100%; text-align: left; font-family: inherit; }
.composer-pill-option:hover { background: var(--color-bg-elevated); }
.composer-pill-option.selected { background: rgba(255,107,53,0.08); color: var(--color-accent); }
.composer-pill-option-sub { font-size: 11px; color: var(--color-text-muted); font-family: "Space Mono", monospace; }

.composer-submit { width: 30px; height: 30px; border-radius: 8px; border: none; background: var(--color-accent); color: #fff; font-size: 16px; font-weight: 600; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.15s; }
.composer-submit:hover:not(:disabled) { transform: translateY(-1px); }
.composer-submit:disabled { opacity: 0.35; cursor: not-allowed; background: var(--color-bg-card); color: var(--color-text-muted); }

.micro-section-label { font-size: 11px; color: var(--color-text-muted); text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 8px; font-family: "Space Mono", monospace; }
.spokesperson-note { margin-top: 10px; padding: 9px 12px; border-radius: 8px; background: rgba(255,107,53,0.08); border: 1px solid rgba(255,107,53,0.25); color: var(--color-text-secondary); font-size: 12px; line-height: 1.45; }
.spokesperson-consent { display: flex; align-items: flex-start; gap: 9px; margin-top: 12px; padding: 10px 12px; border-radius: 8px; background: rgba(255,107,53,0.07); border: 1px solid rgba(255,107,53,0.22); color: var(--color-text-secondary); font-size: 12px; line-height: 1.45; cursor: pointer; }
.spokesperson-consent input { margin-top: 2px; flex: none; cursor: pointer; accent-color: #ff6b35; }
.spokesperson-consent a { color: #ff6b35; }

/* Character thumbnail picker — one-shot character source mode. */
/* Shared dropdown picker (character + voice). Mirrors the editor's
   picker pattern so wizard + editor read as one consistent UI. */
.wiz-picker-block { margin-bottom: 16px; }
.wiz-picker-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; }
.wiz-picker-label { font-size: 12px; color: var(--color-text-secondary); }
.wiz-picker-hint { font-weight: 400; opacity: 0.55; margin-left: 4px; }
.wiz-picker-manage { font-size: 11px; color: var(--color-text-muted); text-decoration: none; }
.wiz-picker-manage:hover { color: var(--color-accent); }

.picker-wrap { position: relative; }
.picker-trigger { display: flex; align-items: center; gap: 10px; width: 100%; padding: 8px 12px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-primary); cursor: pointer; text-align: left; font-family: inherit; font-size: 13px; transition: border-color 0.15s; }
.picker-trigger:hover { border-color: rgba(255,107,53,0.4); }
.picker-trigger-thumb { width: 28px; height: 28px; border-radius: 6px; object-fit: cover; flex-shrink: 0; }
.picker-trigger-glyph { width: 28px; height: 28px; border-radius: 6px; background: var(--color-bg-card); display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; }
.picker-trigger-label { font-weight: 600; flex-shrink: 0; }
.picker-trigger-sub { font-size: 11.5px; color: var(--color-text-muted); margin-left: 4px; flex: 1; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.picker-trigger-caret { font-size: 9px; opacity: 0.55; margin-left: 4px; }

.picker-panel { position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: var(--color-bg-panel); border: 1px solid var(--color-border); border-radius: 10px; box-shadow: 0 10px 28px rgba(0,0,0,0.5); max-height: 360px; overflow-y: auto; padding: 4px; z-index: 30; }
.picker-row { display: flex; align-items: center; gap: 10px; padding: 8px 10px; border-radius: 7px; cursor: pointer; transition: background 0.12s; }
.picker-row:hover { background: var(--color-bg-elevated); }
.picker-row.selected { background: rgba(255,107,53,0.08); }
.picker-row-thumb { width: 44px; height: 44px; border-radius: 6px; object-fit: cover; flex-shrink: 0; background: var(--color-bg-card); }
.picker-row-glyph { width: 44px; height: 44px; border-radius: 6px; background: var(--color-bg-card); display: flex; align-items: center; justify-content: center; font-size: 18px; flex-shrink: 0; }
.picker-row-text { flex: 1; min-width: 0; }
.picker-row-name { font-size: 13px; font-weight: 600; color: var(--color-text-primary); }
.picker-row-desc { font-size: 11px; color: var(--color-text-muted); margin-top: 1px; line-height: 1.4; }
.picker-row-check { color: var(--color-accent); font-size: 14px; font-weight: 700; flex-shrink: 0; margin-left: 4px; }

.character-pick-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 10px; }
.character-pick-card { cursor: pointer; text-align: center; transition: transform 0.15s; }
.character-pick-card:hover { transform: translateY(-2px); }
.character-pick-thumb { position: relative; aspect-ratio: 1/1; border-radius: 8px; overflow: hidden; border: 2px solid var(--color-border); background: var(--color-bg-elevated); display: flex; align-items: center; justify-content: center; transition: border-color 0.15s; font-size: 28px; color: var(--color-text-muted); }
.character-pick-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.character-pick-card.selected .character-pick-thumb { border-color: var(--color-accent); box-shadow: 0 0 0 3px rgba(255,107,53,0.18); }
.character-pick-card.no-thumb .character-pick-thumb { background: var(--color-bg-card); }
.character-pick-check { position: absolute; top: 4px; right: 4px; width: 22px; height: 22px; border-radius: 50%; background: var(--color-accent); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 700; }
.character-pick-name { margin-top: 6px; font-size: 11.5px; color: var(--color-text-primary); line-height: 1.3; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

.image-mode-toggle { display: grid; grid-template-columns: repeat(2, 1fr); gap: 8px; margin-bottom: 12px; }
.image-mode-btn { padding: 9px 12px; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); color: var(--color-text-secondary); font-size: 12px; font-weight: 600; cursor: pointer; transition: 0.15s; }
.image-mode-btn:hover { border-color: rgba(255,107,53,0.35); }
.image-mode-btn.active { border-color: var(--color-accent); background: rgba(255,107,53,0.1); color: var(--color-accent); }
.image-ai-hint { display: flex; gap: 10px; padding: 10px 12px; margin-bottom: 12px; border-radius: 8px; border: 1px solid rgba(255,107,53,0.2); background: rgba(255,107,53,0.08); color: var(--color-text-secondary); font-size: 12px; line-height: 1.5; }
.image-ai-hint strong { color: var(--color-text-primary); }

/* Compact, editor-proportioned tiles. The modal is ~1500px wide; letting the
   grid fill it made each preview a ~380px void — bars stretched into poles and
   the fixed-size radial SVG shrank to a dot. Cap the grid instead. */
.ag-style-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; max-width: 620px; }
.ag-style-opt { background: var(--color-bg-elevated); border: 1.5px solid var(--color-border); border-radius: 8px; padding: 8px 6px 6px; cursor: pointer; display: flex; flex-direction: column; align-items: center; gap: 6px; transition: border-color 0.15s; }
.ag-style-opt:hover { border-color: var(--color-border-active); }
.ag-style-opt.selected { border-color: var(--color-accent); }
.ag-style-mini { width: 100%; height: 64px; border-radius: 5px; display: flex; align-items: flex-end; justify-content: center; gap: 2px; overflow: hidden; padding: 6px 6px 4px; }
.ag-mini-bar { flex: 1; max-width: 14px; border-radius: 2px 2px 0 0; opacity: 0.9; }
.ag-mini-mirror { border-radius: 999px; align-self: center; }
.ag-mini-minimal { flex: 1; max-width: 4px; border-radius: 1px 1px 0 0; opacity: 0.85; }
.ag-style-label { font-size: 10px; color: var(--color-text-muted); font-weight: 500; }
.ag-colors { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.ag-color-swatch { width: 22px; height: 22px; border-radius: 50%; border: 2px solid transparent; cursor: pointer; transition: border-color 0.12s, transform 0.12s; padding: 0; }
.ag-color-swatch:hover { transform: scale(1.15); }
.ag-color-swatch.selected { border-color: #fff; box-shadow: 0 0 0 1px rgba(255,255,255,.25); }
.ag-color-custom { width: 22px; height: 22px; border-radius: 50%; border: 1.5px dashed var(--color-border-active); cursor: pointer; display: flex; align-items: center; justify-content: center; position: relative; overflow: hidden; }
.ag-color-custom input[type="color"] { position: absolute; inset: 0; opacity: 0; width: 100%; height: 100%; cursor: pointer; }
.ag-color-custom-icon { font-size: 13px; color: var(--color-text-muted); pointer-events: none; }
.ag-bg-row { display: grid; grid-template-columns: repeat(4, 1fr); gap: 5px; max-width: 620px; }
.ag-bg-opt { height: 32px; border-radius: 6px; border: 1.5px solid transparent; cursor: pointer; font-size: 9px; font-weight: 600; color: rgba(255,255,255,.7); letter-spacing: .04em; transition: border-color 0.12s; }
.ag-bg-opt:hover { border-color: var(--color-border-active); }
.ag-bg-opt.selected { border-color: #fff; }
.anim-tier-row { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; }
.anim-pace-row { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
.wiz-note { margin: 8px 0 0; font-size: 12px; line-height: 1.45; color: var(--color-text-muted); }
.anim-tier-card { display: flex; flex-direction: column; gap: 3px; padding: 10px 12px; background: var(--color-bg-elevated); border: 1px solid var(--color-border); border-radius: 10px; cursor: pointer; font-family: inherit; text-align: left; transition: border-color .15s, background .15s; min-width: 0; }
.anim-tier-card:hover { border-color: var(--color-text-muted); }
.anim-tier-card.selected { border-color: var(--color-accent); background: rgba(255,107,53,0.08); }
.anim-tier-name { font-size: 13px; font-weight: 600; color: var(--color-text-primary); }
.anim-tier-sub { font-size: 10.5px; color: var(--color-text-muted); }
.anim-tier-cost { font-size: 11px; color: var(--color-accent); font-weight: 600; margin-top: 3px; }
.anim-cost-line { margin-top: 10px; font-size: 12px; color: var(--color-text-muted); }
.anim-cost-line strong { color: var(--color-text-primary); }
.anim-cost-short { color: #f87171; }
.script-detect { margin-top: 10px; display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 10px 12px; border: 1px solid var(--color-border-active, rgba(255,107,53,.4)); border-radius: 8px; font-size: 12.5px; line-height: 1.45; }
.script-detect-btn { padding: 6px 12px; border-radius: 7px; border: 0; background: var(--color-accent, #ff6b35); color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
.anim-cost-warn { margin-top: 8px; padding: 8px 10px; background: rgba(251,191,36,.08); border: 1px solid rgba(251,191,36,.25); border-radius: 7px; font-size: 11.5px; color: #fbbf24; line-height: 1.45; }
/* Visual styles: a sideways rail, one card tall, rather than rows of 200px cards. */
.ai-broll-grid { display: flex; gap: 8px; overflow-x: auto; scroll-snap-type: x mandatory; scroll-padding-inline: 24px; margin: 0 -24px 14px; padding: 0 24px 6px; }
.custom-style-panel { padding: 12px; border-radius: 8px; background: rgba(255,107,53,0.04); border: 1px solid rgba(255,107,53,0.2); margin: -6px 0 14px; }
.ai-broll-card { flex: 0 0 132px; scroll-snap-align: start; min-height: 0; border-radius: 8px; border: 1px solid var(--color-border); background: var(--color-bg-elevated); cursor: pointer; text-align: left; padding: 0; overflow: hidden; transition: 0.15s; display: flex; flex-direction: column; }
.ai-broll-card:hover { border-color: rgba(255,107,53,0.35); transform: translateY(-1px); }
.ai-broll-card.selected { border-color: var(--color-accent); box-shadow: inset 0 0 0 1px rgba(255,107,53,0.2); }
/* Taller art block — face stays in frame because the inline style sets
   background-position to 'center 25%' which anchors the upper third of
   the sample. Falls back to the --style-tone radial when no sample
   image URL is bound. */
.ai-broll-art { display: block; height: 92px; background-repeat: no-repeat; background-color: var(--color-bg-card); border-bottom: 1px solid var(--color-border); }
.ai-broll-art:not([style*="background-image"]) { background: radial-gradient(circle at 30% 20%, var(--style-tone), transparent 34%), linear-gradient(135deg, var(--style-tone), rgba(255,255,255,0.05)); }
.ai-broll-label { display: block; padding: 12px 14px 4px; font-size: 13px; font-weight: 600; color: var(--color-text-primary); }
.ai-broll-hint { display: block; padding: 0 14px 12px; font-size: 11px; color: var(--color-text-muted); line-height: 1.4; }
.ai-broll-label { display: block; padding: 8px 8px 2px; color: var(--color-text-primary); font-size: 12px; font-weight: 700; }
.ai-broll-hint { display: block; padding: 0 8px 8px; color: var(--color-text-muted); font-size: 10px; line-height: 1.3; }

.wizard-visual-tabs { display: flex; gap: 8px; flex-wrap: wrap; }
.wizard-visual-tab {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 8px 12px;
  border-radius: 999px;
  border: 1px solid var(--color-border);
  background: rgba(255,255,255,0.02);
  color: var(--color-text-secondary);
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  transition: 0.2s ease;
}
.wizard-visual-tab:hover {
  border-color: rgba(255,107,53,0.35);
  color: var(--color-text-primary);
}
.wizard-visual-tab.active {
  background: rgba(255,107,53,0.12);
  border-color: var(--color-accent);
  color: var(--color-accent);
  box-shadow: inset 0 0 0 1px rgba(255,107,53,0.18);
}
.wizard-visual-hint {
  margin-top: 10px;
  color: var(--color-text-muted);
  font-size: 11px;
  line-height: 1.45;
}

.image-upload-zone { display: block; border: 1.5px dashed var(--color-border); border-radius: 8px; padding: 24px; text-align: center; cursor: pointer; transition: 0.2s; background: var(--color-bg-elevated); margin-bottom: 14px; }
.image-upload-zone:hover { border-color: var(--color-accent); background: rgba(255,107,53,0.08); }
.image-upload-zone-ico { font-size: 32px; margin-bottom: 8px; }
.image-upload-zone-title { font-size: 13px; font-weight: 600; margin-bottom: 3px; color: var(--color-text-primary); }
.image-upload-zone-hint { font-size: 11px; color: var(--color-text-muted); }
.image-preview-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 8px; margin-bottom: 12px; }
.image-preview-thumb { aspect-ratio: 1; border-radius: 8px; overflow: hidden; position: relative; border: 1px solid var(--color-border); background: var(--color-bg-elevated); }
.image-preview-thumb img { width: 100%; height: 100%; object-fit: cover; display: block; }
.image-preview-name { position: absolute; inset: auto 0 0; padding: 14px 6px 6px; color: #fff; font-size: 10px; line-height: 1.25; overflow: hidden; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; word-break: break-word; background: linear-gradient(180deg, transparent, rgba(0,0,0,0.72)); }
.image-preview-add { aspect-ratio: 1; border-radius: 8px; border: 1.5px dashed var(--color-border); display: flex; align-items: center; justify-content: center; color: var(--color-text-muted); background: var(--color-bg-elevated); cursor: pointer; font-size: 24px; }
.image-preview-add:hover { border-color: var(--color-accent); color: var(--color-accent); }

@media (max-width: 680px) {
  .niche-grid { grid-template-columns: repeat(2, 1fr); }
  .source-type-grid { grid-template-columns: repeat(2, 1fr); }
  .settings-2col { grid-template-columns: 1fr; }
  .niche-preset-summary { grid-template-columns: repeat(2, 1fr); }
  .ai-broll-grid { grid-template-columns: repeat(2, 1fr); }
}

/* One-shot plan review (step 5) */
.plan-inferred-note { display: inline-flex; align-items: center; gap: 8px; margin: -8px 0 14px; padding: 6px 12px; border: 1px solid var(--color-border); border-radius: 999px; font-size: 12px; color: var(--color-text-muted); background: var(--color-bg-card, rgba(255,255,255,0.02)); }
.plan-inferred-back { background: none; border: none; color: var(--color-accent, #ff6b35); font-size: 12px; cursor: pointer; padding: 0; }
.plan-inferred-back:hover { text-decoration: underline; }
.plan-scenes { display: flex; flex-direction: column; gap: 10px; max-height: 42vh; overflow-y: auto; padding-right: 4px; }
.plan-scene { border: 1px solid var(--color-border); border-radius: 12px; padding: 10px 12px; background: var(--color-surface, rgba(255,255,255,0.02)); }
.plan-scene-num { font-size: 11px; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--color-text-muted); margin-bottom: 6px; }
.plan-scene-script { width: 100%; border: none; background: transparent; color: var(--color-text-primary); font-size: 14px; line-height: 1.5; resize: vertical; outline: none; font-family: inherit; }
.plan-scene-visual-wrap { margin-top: 8px; }
.plan-scene-toggle { background: none; border: none; padding: 0; font-size: 11px; font-weight: 600; color: var(--color-text-muted); cursor: pointer; }
.plan-scene-toggle:hover { color: var(--color-text-primary); }
.plan-scene-visual { margin-top: 4px; font-size: 12px; color: var(--color-text-muted); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.plan-scene-edit { margin-top: 6px; display: flex; flex-direction: column; gap: 4px; }
.plan-scene-edit-label { font-size: 10px; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: var(--color-text-muted); }
.plan-scene-edit-area, .plan-scene-edit-input { width: 100%; background: var(--color-bg-elevated); border: 1px solid var(--color-border); border-radius: 6px; padding: 6px 8px; font-size: 12px; line-height: 1.45; color: var(--color-text-primary); outline: none; font-family: inherit; resize: vertical; }
.plan-scene-edit-area:focus, .plan-scene-edit-input:focus { border-color: var(--color-accent); }
.plan-toggles { display: flex; flex-wrap: wrap; gap: 18px; margin-top: 16px; }
.plan-toggle { display: flex; align-items: center; gap: 8px; font-size: 13px; color: var(--color-text-primary); cursor: pointer; }
.plan-toggle input { width: 16px; height: 16px; accent-color: var(--color-primary, #ff6b35); cursor: pointer; }
.plan-toggle-mood { color: var(--color-text-muted); }
.plan-meta { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: 14px; font-size: 12px; color: var(--color-text-muted); }
.plan-meta-cost { font-weight: 700; color: var(--color-text-primary); }

/* ── Phone: the wizard becomes the screen ──────────────────────────────
   On desktop this is a card floating over the app, which is right there and
   wrong on a phone: a 16px overlay inset leaves the tab bar and dashboard
   showing round the edges of the thing you are supposed to be filling in.
   Full bleed, a sticky footer for the step controls, and the path cards
   compacted so all three choices fit roughly one screen instead of three.

   Deliberately last in the file: the 900/640/680px blocks above only set grid
   columns, so nothing here fights them — but later-and-equal wins in this
   codebase, and I would rather that be on purpose. */
@media (max-width: 860px) {
  .modal-overlay { padding: 0 !important; align-items: stretch; }

  .modal.wizard-modal {
    width: 100%;
    max-width: none;
    height: 100dvh;
    max-height: none;
    border: none;
    border-radius: 0;
    box-shadow: none;
    padding: 0 16px;
  }
  .wizard-head { margin: 0 -16px 6px; padding: calc(12px + env(safe-area-inset-top)) 60px 0 16px; }
  .wizard-head:has(.wizard-steps) { padding-bottom: 12px; margin-bottom: 14px; }
  .wiz-pair { grid-template-columns: minmax(0, 1fr); gap: 12px; }
  .anim-tier-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }

  /* A 44px target, clear of the notch. */
  .wizard-close {
    top: calc(10px + env(safe-area-inset-top));
    right: 8px;
    width: 44px;
    height: 44px;
  }
  .modal-title { font-size: 19px; padding-right: 44px; }
  .modal-subtitle { margin-bottom: 16px; }

  /* Back / Next stay on screen while the content scrolls under them. Without
     this you scroll to the bottom of a long step to find the only way on. */
  .modal-actions {
    position: sticky;
    bottom: 0;
    margin: 20px -16px 0;
    padding: 12px 16px calc(12px + env(safe-area-inset-bottom));
    background: var(--color-bg-panel);
    border-top: 1px solid var(--color-border);
    gap: 8px;
  }
  .modal-actions .btn { flex: 1; justify-content: center; min-height: 44px; }
  /* The discard warning pushed the buttons off the row when it appeared. */
  .modal-actions .discard-warn { flex: 1 0 100%; margin: 0 0 4px; text-align: center; }

  /* Three ~400px cards was most of three screens before you had seen your
     options. The descriptions stay; the padding and the tag rows go. */
  .path-card { min-height: 0; padding: 15px 16px; }
  .path-card-icon { font-size: 22px; margin-bottom: 6px; }
  .path-card-title { font-size: 16px; }
  .path-card-desc { font-size: 12.5px; }
  .path-picker-grid { gap: 10px; }

  /* Visual styles become a swipe rail instead of a grid. Six styles in two
     columns of 200px cards is ~600px of form before the next question — and
     the form already has several. Sideways costs one card's height and keeps
     every option reachable, which a "show 4, tap for more" would not.

     The overlay is deliberately bled to the screen edges so the rail runs off
     the side of the phone: that is the affordance telling you it scrolls. */
  .ai-broll-grid {
    display: flex;
    grid-template-columns: none;
    gap: 10px;
    overflow-x: auto;
    scroll-snap-type: x mandatory;
    -webkit-overflow-scrolling: touch;
    margin: 0 -16px 14px;
    padding: 0 16px 4px;
    scroll-padding-inline: 16px;
  }
  .ai-broll-grid::-webkit-scrollbar { display: none; }
  .ai-broll-card {
    flex: 0 0 148px;
    min-height: 0;
    scroll-snap-align: start;
  }
  .ai-broll-card:hover { transform: none; }
  .ai-broll-art { height: 104px; }
  .ai-broll-label { padding: 9px 10px 2px; font-size: 12.5px; }
  .ai-broll-hint {
    padding: 0 10px 10px; font-size: 10.5px;
    display: -webkit-box; -webkit-line-clamp: 2; line-clamp: 2;
    -webkit-box-orient: vertical; overflow: hidden;
  }

  .wizard-steps { margin-bottom: 0; }
  .wizard-step span { font-size: 11px; }
  .wizard-connector { width: 16px; margin: 0 2px; }
}
.review-script-toggle { display: flex; align-items: center; gap: 8px; font-size: 12.5px; color: var(--color-text-secondary); margin: 6px 0 10px; cursor: pointer; }
.review-script-toggle input { accent-color: var(--color-accent); }
</style>
