<script setup>
import { computed, ref, watch } from 'vue'
import { Gift, Tag, ChevronRight, MapPin, Users } from 'lucide-vue-next'
import { fmt12 } from '../../lib/slots.js'
import { avatarColor } from '../../lib/avatarColor.js'
import { meetupState, STATE_META } from '../../customer/meetup.js'
const props = defineProps({ game: { type: Object, required: true }, preview: Boolean })

// Only the homepage carousel and Events grid use cover thumbnails. Prefer
// the resized cover, then the same first original shown on the detail page.
const coverSources = computed(() => {
  if (!props.preview) return []
  const { cover, images, photos, photo_url } = props.game
  const valid = url => typeof url === 'string' && url.trim()
  const first = list => Array.isArray(list) && list.find(valid)
  const original = first(images) || first(photos) || photo_url
  return [...new Set([cover, original].filter(valid).map(url => url.trim()))]
})
const coverIndex = ref(0)
const coverUrl = computed(() => coverSources.value[coverIndex.value])
watch(coverSources, () => { coverIndex.value = 0 })
// Lifecycle chip — only shown when it says something beyond "open for joins".
const lifeState = computed(() => meetupState(props.game))
const lifeMeta = computed(() => lifeState.value !== 'open' ? STATE_META[lifeState.value] : null)
const isTourn = computed(() => props.game.game_type === 'tournament')
const isEvent = computed(() => props.game.game_type === 'event')
const typeLabel = computed(() => isTourn.value ? 'Tournament' : isEvent.value ? 'Hangout' : 'Game')
const topClass = computed(() => isTourn.value ? 'is-tourn' : isEvent.value ? 'is-event' : 'is-game')
const link = computed(() => isTourn.value ? `/tournaments/${props.game.id}` : `/games/${props.game.id}`)
const membersOnly = computed(() => props.game.community_id && props.game.community_public !== true)
const canQueue = computed(() => lifeState.value === 'waitlisted' && props.game.allow_waitlist !== false)
const availability = computed(() => {
  if (lifeState.value === 'waitlisted' && !canQueue.value) return 'Full'
  if (lifeMeta.value) return lifeMeta.value.label
  if (isTourn.value || !Number(props.game.max_players) || props.game.joinedCount == null) return ''
  const left = Number(props.game.max_players) - Number(props.game.joinedCount) - Number(props.game.heldCount || 0)
  return left > 0 ? left + (left === 1 ? ' spot left' : ' spots left') : ''
})
const action = computed(() => {
  if (!props.preview) return props.game.approval_mode === 'instant' ? 'Join now' : 'Join'
  if (membersOnly.value || isTourn.value) return 'View details'
  if (canQueue.value) return 'Join waitlist'
  if (lifeState.value !== 'open') return 'View details'
  return props.game.approval_mode === 'instant' ? 'Join now' : 'Request to join'
})

// Time leads (the timeline already groups by day); a short date tags along so the
// card still reads standalone (home slider, profile) and in the "Anytime" group.
const timeLabel = computed(() => props.game.start_time ? fmt12(props.game.start_time) : (props.game.game_date ? 'All day' : 'Anytime'))
const date = computed(() => {
  if (!props.game.game_date) return null
  const day = new Date(props.game.game_date + 'T00:00:00')
  return Number.isNaN(day.getTime()) ? null : day
})
const dateSub = computed(() => date.value?.toLocaleDateString('en-US', { weekday: 'short', day: 'numeric', month: 'short' }))
const activity = computed(() => {
  const sport = props.game.sport
  if (!sport || sport === props.game.title) return typeLabel.value
  return sport + ' ' + typeLabel.value.toLowerCase()
})
</script>

<template>
  <router-link :to="link" class="gc" :class="[topClass, { 'gc-preview': preview, 'gc-with-cover': coverUrl }]">
    <div v-if="preview" class="gc-schedule">
      <time v-if="date" class="gc-calendar" :datetime="game.game_date">
        <span>{{ date.toLocaleDateString('en-US', { month: 'short' }) }}</span>
        <b>{{ date.getDate() }}</b>
      </time>
      <div class="gc-when">
        <strong><template v-if="date">{{ date.toLocaleDateString('en-US', { weekday: 'short' }) }}, </template>{{ timeLabel }}</strong>
        <span>{{ activity }}</span>
      </div>
      <span v-if="availability" class="gc-state" :class="'st-' + lifeState">{{ availability }}</span>
    </div>
    <div v-else class="gc-meta">
      <span class="gc-time">{{ timeLabel }}</span>
      <span v-if="dateSub" class="gc-date-s">{{ dateSub }}</span>
      <span v-if="lifeMeta" class="gc-state" :class="'st-' + lifeState">{{ lifeMeta.label }}</span>
      <span class="gc-type" :class="topClass">{{ typeLabel }}<template v-if="game.sport"> · {{ game.sport }}</template></span>
      <span v-if="membersOnly" class="gc-mem" title="Community members only — join the community to join this event">Members</span>
    </div>
    <img v-if="coverUrl" :key="coverUrl" class="gc-cover" :src="coverUrl" alt=""
      loading="lazy" decoding="async" width="92" height="92" @error="coverIndex++" />
    <div class="gc-title">{{ game.title || game.sport || typeLabel }}</div>
    <div class="gc-context">
      <div v-if="game.communityName || game.hostName" class="gc-host">
        <template v-if="game.communityName">
          <span class="gc-host-av" :style="game.communityAvatar ? { backgroundImage: `url(${game.communityAvatar})` } : { background: avatarColor(game.communityName) }"><Users v-if="!game.communityAvatar" :size="11" /></span>
          <span class="gc-host-t">By {{ game.communityName }}<template v-if="!/communit(y|ies)\s*$/i.test(game.communityName)"> community</template></span>
        </template>
        <template v-else>
          <span class="gc-host-av" :style="game.hostAvatar ? { backgroundImage: `url(${game.hostAvatar})` } : { background: avatarColor(game.hostName) }">{{ game.hostAvatar ? '' : (game.hostName[0] || '?').toUpperCase() }}</span>
          <span class="gc-host-t">By {{ game.hostName }}</span>
        </template>
      </div>
      <div v-if="!preview && (game.custom_location_name || game.locationName)" class="gc-loc"><MapPin :size="12" /> {{ game.custom_location_name || game.locationName }}</div>
      <span v-if="preview && membersOnly" class="gc-mem">Members only</span>
      <div v-if="Number(game.prize_pot) > 0" class="gc-prize"><Gift :size="12" /> {{ game.currency }} {{ Number(game.prize_pot).toLocaleString() }} prize pot</div>
      <!-- Going stack — overlapping avatars of accepted players (+N) -->
      <div v-if="game.goingAvatars?.length || (preview && game.joinedCount > 0)" class="gc-going">
        <span v-for="(p, i) in game.goingAvatars?.slice(0, preview ? 3 : 4)" :key="i" class="gc-go-av"
          :style="p.avatar ? { backgroundImage: `url(${p.avatar})` } : { background: avatarColor(p.name), color: '#fff' }" :title="p.name">{{ p.avatar ? '' : (p.name || '?')[0].toUpperCase() }}</span>
        <span v-if="!preview && game.joinedCount > 4" class="gc-go-more">+{{ game.joinedCount - 4 }}</span>
        <span class="gc-go-t">{{ game.joinedCount }} going</span>
      </div>
    </div>
    <div class="gc-spacer"></div>
    <div class="gc-foot">
      <span v-if="preview" class="gc-price">
        <template v-if="Number(game.price_per_person) > 0"><b>{{ game.currency }} {{ Number(game.price_per_person).toLocaleString() }}</b> {{ isTourn ? 'per team' : 'per person' }}</template>
        <template v-else><b>Free entry</b></template>
      </span>
      <span v-else class="gc-price"><Tag :size="12" />
        <template v-if="Number(game.price_per_person) > 0"><b>{{ Number(game.price_per_person).toLocaleString() }} {{ game.currency }}</b> / {{ isTourn ? 'Team' : 'Person' }}</template>
        <template v-else><b>Free</b> entry</template>
      </span>
      <span class="gc-join">{{ action }} <ChevronRight :size="14" /></span>
    </div>
  </router-link>
</template>

<style scoped>
/* Accent per type — the type chip and Join pill pick this up. */
.gc { --gc: #1d4ed8; }
.gc.is-tourn { --gc: #e11d48; }
.gc.is-event { --gc: #b45309; }

.gc { display: flex; flex-direction: column; align-self: start; width: 450px; max-width: 100%; justify-self: start; background: var(--surface, #ffffff); border: 1px solid var(--border, #e8edf3); border-radius: 18px; padding: 15px 17px 14px; text-decoration: none; transition: transform .12s, box-shadow .12s; box-shadow: 0 1px 2px rgba(15,23,42,.05), 0 5px 16px rgba(15,23,42,.07); }
.gc:hover { transform: translateY(-3px); box-shadow: 0 14px 30px rgba(15,23,42,.13); }

/* time · date ........ type chip */
.gc-meta { display: flex; align-items: center; gap: 8px; min-width: 0; flex-wrap: wrap; row-gap: 5px; }
.gc-time { font-size: 13.5px; font-weight: 900; color: var(--gc); letter-spacing: -.01em; }
.gc-date-s { font-size: 12px; font-weight: 700; color: var(--text-light, #94a3b8); white-space: nowrap; }
.gc-type { margin-left: auto; flex-shrink: 0; font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: var(--gc); background: color-mix(in srgb, var(--gc) 10%, var(--surface, white)); padding: 3px 9px; border-radius: 999px; max-width: 100%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
/* lifecycle chip (Waitlist / Locked / Live now / Ended / Cancelled) */
.gc-state { flex-shrink: 0; font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; padding: 3px 9px; border-radius: 999px; white-space: nowrap; }
.gc-state.st-waitlisted { background: var(--warning-bg, #fef3c7); color: var(--warning-ink, #92400e); }
.gc-state.st-locked { background: var(--bg, #f1f5f9); color: var(--text-secondary, #475569); }
.gc-state.st-active { background: var(--success-bg, #dcfce7); color: var(--success-ink, #15803d); }
.gc-state.st-archived { background: var(--bg, #f1f5f9); color: var(--text-light, #94a3b8); }
.gc-state.st-cancelled { background: var(--danger-bg, #fee2e2); color: var(--danger-ink, #b91c1c); }

.gc-title { font-size: 17.5px; font-weight: 900; color: var(--text, #0f172a); letter-spacing: -.01em; line-height: 1.25; margin-top: 6px; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }

/* Host + venue context rows (Luma-style trust signals) */
.gc-host { display: flex; align-items: center; gap: 7px; margin-top: 8px; min-width: 0; }
.gc-host-av { width: 20px; height: 20px; border-radius: 50%; background: var(--gc); background-size: cover; background-position: center; color: #fff; font-size: 10.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
.gc-host-t { font-size: 12.5px; font-weight: 700; color: var(--text-secondary, #475569); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.gc-loc { display: flex; align-items: center; gap: 5px; font-size: 12.5px; color: var(--text-light, #94a3b8); font-weight: 600; margin-top: 5px; min-width: 0; }
.gc-loc svg { flex-shrink: 0; }

.gc-prize { align-self: flex-start; display: inline-flex; align-items: center; gap: 5px; font-size: 11.5px; font-weight: 800; color: var(--warning-ink, #92400e); background: var(--warning-bg, #fef3c7); border: 1px solid var(--warning-border, #fde68a); padding: 3px 8px; border-radius: 999px; margin-top: 8px; }

/* Overlapping going-avatars stack */
.gc-going { display: flex; align-items: center; margin-top: 10px; }
.gc-go-av { width: 24px; height: 24px; border-radius: 50%; background: #cbd5e1; background-size: cover; background-position: center; color: var(--text-secondary, #475569); font-size: 10.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; border: 2px solid #fff; margin-left: -8px; }
.gc-go-av:first-child { margin-left: 0; }
.gc-go-more { margin-left: -8px; height: 24px; min-width: 24px; padding: 0 6px; border-radius: 999px; background: var(--bg, #f1f5f9); border: 2px solid #fff; color: var(--text-secondary, #475569); font-size: 10.5px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; }
.gc-go-t { margin-left: 8px; font-size: 12px; font-weight: 700; color: var(--text-muted, #64748b); }

/* price ........ Join */
/* The spacer grows when the card is stretched to match a taller sibling (home
   slider rows), pinning the footer to the card bottom; 12px is the normal gap. */
.gc-spacer { flex: 1 1 auto; min-height: 12px; }
.gc-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-top: 11px; border-top: 1px solid var(--border, #f1f5f9); }
.gc-price { display: inline-flex; align-items: center; gap: 5px; font-size: 12.5px; color: var(--text-muted, #64748b); font-weight: 600; min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.gc-price svg { color: var(--text-light, #94a3b8); flex-shrink: 0; }
.gc-price b { color: var(--text, #0f172a); font-weight: 800; }
.gc-join { display: inline-flex; align-items: center; gap: 2px; flex-shrink: 0; font-size: 12.5px; font-weight: 800; color: #fff; background: var(--gc); padding: 8px 12px 8px 14px; border-radius: 999px; }
.gc-join svg { transition: transform .12s; }
.gc:hover .gc-join svg { transform: translateX(2px); }

/* Phone: tighter paddings, >=44px Join tap target. Mobile-only — desktop unchanged. */
@media (max-width: 760px) {
  .gc { padding: 13px 14px 12px; }
  .gc-title { font-size: 16px; margin-top: 5px; }
  .gc-host { margin-top: 6px; }
  .gc-host-t, .gc-loc { font-size: 12px; }
  .gc-going { margin-top: 8px; }
  .gc-prize, .gc-instant { margin-top: 6px; font-size: 11px; }
  .gc-spacer { min-height: 10px; }
  .gc-foot { padding-top: 9px; }
  .gc-join { padding: 11px 14px 11px 16px; font-size: 14px; min-height: 44px; }
}

/* Phone: cap the card below the track width so a sliver of the NEXT card
   always peeks — the visual cue that the row scrolls horizontally. */
@media (max-width: 760px) {
  .gc { max-width: 88%; }
}
.gc-mem { display: inline-flex; align-items: center; font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: var(--success-ink, #0f766e); background: var(--success-bg, #ccfbf1); border-radius: 999px; padding: 3px 8px; margin-inline-start: 6px; }
.gc-context { display: contents; }

/* Homepage carousel and Events grid. The date tab uses the Events section's amber palette. */
.gc.gc-preview {
  width: 410px;
  padding: 18px;
  border-radius: 16px;
  box-shadow: var(--shadow-sm);
  transition: border-color .15s;
  container-type: inline-size;
}
.gc-preview:hover, .gc-preview:focus-visible { transform: none; border-color: var(--info-ink); }
.gc-preview:focus-visible { outline: 2px solid var(--info-ink); outline-offset: -2px; }
.gc-schedule { display: flex; align-items: center; gap: 12px; }
.gc-calendar {
  flex: 0 0 46px;
  text-align: center;
  color: var(--text);
  border-radius: 10px;
  overflow: hidden;
  background: var(--canvas);
  box-shadow: inset 0 0 0 1px var(--border);
}
.gc-calendar span { display: block; background: #ffc567; color: #442700; font-size: 12px; font-weight: 800; line-height: 19px; }
.gc-calendar b { font-size: 20px; line-height: 29px; letter-spacing: -.03em; }
.gc-when { display: grid; min-width: 0; gap: 3px; line-height: 1.3; }
.gc-when strong { font-size: 16px; color: var(--text); letter-spacing: -.02em; }
.gc-when span { font-weight: 600; color: var(--text-secondary); font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.gc-preview .gc-state, .gc-preview .gc-mem {
  margin-inline-start: auto;
  text-transform: none;
  letter-spacing: normal;
  font-weight: 700;
  font-size: 12px;
  padding: 5px 10px;
}
.gc-preview .st-open { background: var(--success-bg); color: var(--success-ink); }
.gc-preview .gc-title { font-size: 19px; line-height: 1.3; font-weight: 700; letter-spacing: -.025em; margin: 15px 0 0; overflow-wrap: anywhere; }
.gc-preview .gc-context { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; margin-top: auto; }
.gc-preview .gc-context:has(> *) { padding-top: 12px; }
.gc-preview .gc-host, .gc-preview .gc-going, .gc-preview .gc-prize { margin-top: 0; }
.gc-preview .gc-host { flex: 1 1 115px; }
.gc-preview .gc-host-t, .gc-preview .gc-go-t { font-size: 13px; font-weight: 550; color: var(--text-secondary); }
.gc-preview .gc-host-av { width: 24px; height: 24px; }
.gc-preview .gc-go-av { border-color: var(--surface); }
.gc-preview .gc-spacer { flex: none; min-height: 15px; }
.gc-preview .gc-foot { padding-top: 13px; gap: 8px; }
.gc-preview .gc-price { flex-wrap: wrap; color: var(--text-secondary); font-size: 12px; gap: 1px 5px; align-items: baseline; white-space: normal; }
.gc-preview .gc-price b { font-size: 16px; letter-spacing: -.02em; overflow-wrap: anywhere; }
.gc-preview .gc-join { background: #1d55da; padding: 0 13px 0 16px; min-height: 40px; gap: 5px; font-size: 14px; font-weight: 700; border-radius: 10px; }
.gc-preview:hover .gc-join { background: #1744b0; }
.gc-preview.gc-with-cover {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  grid-template-rows: auto 1fr auto auto auto;
  column-gap: 13px;
}
.gc-with-cover :is(.gc-schedule, .gc-spacer, .gc-foot) { grid-column: 1 / -1; }
.gc-cover {
  grid-column: 2;
  grid-row: 2 / 4;
  align-self: center;
  margin-top: 15px;
  width: clamp(64px, 24cqw, 88px);
  height: auto;
  aspect-ratio: 1;
  object-fit: cover;
  border-radius: 12px;
  background: var(--canvas);
}
.gc-with-cover .gc-title { align-self: start; }
.gc-with-cover .gc-context { min-width: 0; }
@container (max-width: 350px) {
  .gc-with-cover .gc-go-av { display: none; }
  .gc-with-cover .gc-go-t { margin: 0; }
}
@media (max-width: 760px) {
  .gc.gc-preview { padding: 14px; max-width: 94%; }
  .gc-preview .gc-join { min-height: 44px; }
}
@container (max-width: 310px) {
  .gc-cover { grid-row: 2; width: 56px; }
  .gc-with-cover .gc-context { grid-column: 1 / -1; }
  .gc-schedule { gap: 8px; }
  .gc-when strong { font-size: 14px; }
  .gc-when span { font-size: 12px; }
  .gc-preview .gc-state { padding: 4px 7px; font-size: 11px; }
  .gc-preview .gc-title { font-size: 17px; }
  .gc-preview .gc-join { font-size: 13px; gap: 2px; padding: 0 8px 0 11px; }
  .gc-preview .gc-price { flex-direction: column; }
}
@container (max-width: 249px) {
  .gc-preview .gc-go-av { display: none; }
  .gc-preview .gc-go-t { margin: 0; }
}
@media (prefers-reduced-motion: reduce) {
  .gc-preview, .gc-preview .gc-join svg { transition: none; }
  .gc-preview:hover .gc-join svg { transform: none; }
}
</style>
