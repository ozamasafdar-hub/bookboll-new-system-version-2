<script setup>
import { computed, onMounted, ref } from 'vue'
import { Check, Copy, Globe, LockKeyhole, RefreshCw, Share2, TriangleAlert, UserPlus, X } from 'lucide-vue-next'
import { appBaseUrl } from '../../lib/appBase.js'
import { playerLinkRequest } from '../apiGames.js'

const props = defineProps({ gameId: { type: String, required: true }, embedded: Boolean })
const dialog = ref(null)
const settings = ref(null)
const saving = ref(false)
const error = ref('')
const copied = ref('')
const replacing = ref(false)
const fallback = ref('')
const publicUrl = computed(() => appBaseUrl() + '/games/' + props.gameId)
const privateUrl = computed(() => publicUrl.value + '#player=' + settings.value.token)
const groups = computed(() => [
  { key: 'private', icon: LockKeyhole, title: 'Private link', tag: 'No payment', description: 'For already confirmed players only.' },
  { key: 'public', icon: Globe, title: 'Public link', tag: settings.value?.paid ? 'Paid spots' : 'Free event',
    description: settings.value?.paid ? 'New players pay online to confirm.' : 'Share with anyone who wants to join.' },
])

async function update(options = {}) {
  if (saving.value) return
  saving.value = true
  fallback.value = copied.value = error.value = ''
  replacing.value = false
  try {
    const result = await playerLinkRequest(props.gameId, 'player-link', options)
    if (result?.token) settings.value = result
    else error.value = result?.error || 'Links are not ready yet. Try again in a moment.'
  } catch { error.value = 'Could not load your links. Please try again.' }
  finally { saving.value = false }
}

function open() {
  settings.value = null
  dialog.value.showModal()
  update()
}
onMounted(() => { if (props.embedded) update() })

async function send(key, share) {
  const isPrivate = key === 'private'
  const url = isPrivate ? privateUrl.value : publicUrl.value
  const { host, title, paid } = settings.value
  const text = isPrivate
    ? host + ' has invited you to join “' + title + '”. Please don’t share this link with anyone. It’s only for already confirmed players. No payment is required.'
    : 'Join ' + host + ' at “' + title + '” on Bookboll.' + (paid ? ' Pay online to secure your spot.' : '')
  fallback.value = copied.value = ''
  try {
    if (share) {
      if (navigator.share) await navigator.share({ title, text, url })
      else window.open('https://wa.me/?text=' + encodeURIComponent(text + '\n' + url), '_blank', 'noopener,noreferrer')
    } else {
      await navigator.clipboard.writeText(url)
      copied.value = key
      setTimeout(() => { if (copied.value === key) copied.value = '' }, 2200)
    }
  } catch (e) {
    if (e.name !== 'AbortError') fallback.value = key
  }
}
</script>

<template>
  <button v-if="!embedded" class="invite-open" type="button" @click="open"><UserPlus :size="17"/> Invite players</button>
  <component :is="embedded ? 'section' : 'dialog'" ref="dialog" class="invite-panel" aria-label="Invite players">
    <header v-if="!embedded"><h2>Invite players</h2><button type="button" aria-label="Close invitations" @click="dialog.close()"><X :size="20"/></button></header>
    <p v-if="error" role="alert">{{ error }} <button type="button" @click="update()">Retry</button></p>
    <p v-else-if="!settings" role="status">Getting your links…</p>
    <template v-if="settings">
      <p class="tip">Both links use the same spots. Invite confirmed players first.</p>
      <section v-for="group in groups" :key="group.key" :class="group.key" :aria-label="group.title">
        <h3>
          <component :is="group.icon" :size="17"/>{{ group.title }}
          <span><TriangleAlert v-if="group.key === 'private'" :size="14" aria-hidden="true"/>{{ group.tag }}</span>
        </h3>
        <p>{{ group.description }}</p>
        <template v-if="group.key === 'private'">
          <div class="approval" role="group" aria-label="How should new private requests be approved?">
            <button v-for="auto in [false,true]" :key="String(auto)" type="button" :aria-pressed="settings.auto_approve === auto" :disabled="saving" @click="update({ auto_approve: auto })">
              <Check v-if="settings.auto_approve === auto" :size="15"/>{{ auto ? 'Auto-approve' : 'Approve each' }}
            </button>
          </div>
          <p class="hint">{{ settings.auto_approve ? 'Anyone with this link joins free instantly.' : 'Approve requests in Manage players.' }}</p>
        </template>
        <div class="actions">
          <button type="button" :disabled="saving || !!error" @click="send(group.key, false)"><component :is="copied === group.key ? Check : Copy" :size="16"/> {{ copied === group.key ? 'Copied!' : 'Copy link' }}</button>
          <button type="button" :disabled="saving || !!error" @click="send(group.key, true)"><Share2 :size="16"/> Share</button>
        </div>
        <input v-if="fallback === group.key" aria-label="Select and copy the link" readonly :value="group.key === 'private' ? privateUrl : publicUrl" @focus="$event.target.select()"/>
      </section>
      <div class="reset">
        <button v-if="!replacing" type="button" :disabled="saving" @click="replacing = true"><RefreshCw :size="13"/> Replace private link</button>
        <template v-else>
          <p>Disable the old link? Existing players and requests stay.</p>
          <button type="button" @click="replacing = false">Keep link</button>
          <button type="button" @click="update({ reset: true })">Replace link</button>
        </template>
      </div>
    </template>
  </component>
</template>

<style scoped>
.invite-open,.invite-panel button{display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:42px;border:1px solid var(--border);border-radius:10px;font:inherit;font-weight:650;font-size:14px;cursor:pointer;background:var(--surface);color:var(--text);padding:6px 10px}
.invite-open{min-height:44px;color:var(--brand-ink);background:var(--info-bg,var(--surface));width:100%}
.invite-panel{color:var(--text);text-align:start;box-sizing:border-box}
dialog.invite-panel{margin:auto;border:1px solid var(--border);border-radius:20px;padding:18px;width:min(440px,calc(100% - 24px));max-height:92dvh;background:var(--surface);overscroll-behavior:contain}
dialog.invite-panel::backdrop{background:rgba(4,15,32,.58)}
.invite-panel header,.invite-panel h3{display:flex;align-items:center;gap:8px}
.invite-panel header{justify-content:space-between}
.invite-panel h2,.invite-panel h3{margin:0;font-size:19px;line-height:1.3}
.invite-panel h3{font-size:16px;flex-wrap:wrap}
.invite-panel p{font-size:13px;line-height:1.45;margin:5px 0 0;color:var(--text-secondary)}
.invite-panel .tip{margin:10px 0 14px}
.invite-panel>section{border:1px solid var(--border);padding:15px;border-radius:14px;margin-top:12px;--tone:var(--brand-ink);--button:#1d54d9}
.invite-panel .private{--tone:var(--success-ink,#108674);--button:#087466}
.invite-panel h3>svg{color:var(--tone)}
.invite-panel h3 span{display:inline-flex;align-items:center;gap:5px;margin-inline-start:auto;white-space:nowrap;font-size:12px;color:var(--tone);padding:4px 8px;background:color-mix(in srgb,var(--tone) 11%,transparent);border-radius:20px}
.invite-panel .private h3 span{
  color:var(--warning-ink);
  background:color-mix(in srgb,#facc15 18%,var(--surface));
  border:1px solid var(--warning-border);
}
:global(html.cust-dark .invite-panel .private h3 span){color:#ffe16d}
.invite-panel .actions,.invite-panel .approval{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-top:12px}
.invite-panel .approval{border-radius:11px;padding:3px;gap:3px;background:var(--bg)}
.invite-panel .approval button{background:transparent;border-color:transparent;font-size:13px;min-height:40px;padding:4px;color:var(--text-secondary)}
.invite-panel .approval [aria-pressed=true]{color:var(--tone);background:var(--surface);border-color:var(--tone)}
.invite-panel .actions button:last-child{background:var(--button);color:white;border:0}
.invite-panel .hint{font-size:12px}
.invite-panel .reset{text-align:center;margin-top:4px}
.invite-panel .reset button{font-size:12px;color:var(--text-secondary);background:transparent;border:0}
.invite-panel button:hover,.invite-open:hover{border-color:var(--brand-ink);filter:brightness(.95)}
.invite-panel button:disabled{cursor:wait;opacity:.65}
.invite-panel input{width:100%;margin-top:8px}
@media(max-width:390px){dialog.invite-panel{padding:12px}.invite-panel>section{padding:12px}.invite-panel h3{font-size:15px}.invite-panel .actions button{min-height:44px}}
@media(max-width:360px){.invite-panel .approval button{font-size:12px;gap:3px;white-space:nowrap}.invite-panel .approval svg{display:none}}
</style>
