<script setup>
import WhatsappIcon from './WhatsappIcon.vue'

defineProps({
  kind: { type: String, required: true },
  title: { type: String, required: true },
})
</script>

<template>
  <header class="marketing-banner" :class="kind">
    <h1>{{ title }}</h1>
    <div class="summary"><slot name="summary" /></div>
    <div v-if="$slots.actions" class="actions"><slot name="actions" /></div>
    <div class="scene" aria-hidden="true">
      <svg viewBox="0 0 430 170" fill="none" stroke-linecap="round" stroke-linejoin="round">
        <!-- The same court, viewed behind a conversation or a pair of match tickets. -->
        <path d="M0 170C86 152 151 55 241 56S366 15 430 19V170Z" fill="var(--hills)"/>
        <path d="M10 170C123 91 190 109 290 99S402 63 430 60V170Z" fill="var(--ridge)"/>
        <path d="M56 170 178 115H430V170Z" fill="var(--court)"/>
        <path d="M78 170 188 120H430M144 140H430M209 170l39-50m109 0 70 50" stroke="var(--sky)" stroke-width="2"/>
        <g v-if="kind === 'promo'">
          <path d="M74 82q40-22 66 28t30-47M322 118q44 27 95-32" stroke="var(--accent)" stroke-width="2" stroke-dasharray="4 6"/>
          <g transform="translate(214 16) rotate(13)">
            <path d="M11 0H135Q146 0 146 11V36a11 11 0 0 0 0 22V83Q146 94 135 94H11Q0 94 0 83V58a11 11 0 0 0 0-22V11Q0 0 11 0" fill="#ed8125" stroke="#ed8125" stroke-width="6"/>
            <path d="M11 0H135Q146 0 146 11V36a11 11 0 0 0 0 22V83Q146 94 135 94H11Q0 94 0 83V58a11 11 0 0 0 0-22V11Q0 0 11 0" transform="translate(-2 -4)" fill="#ffbf3f"/>
            <path d="M108 0V86" stroke="#fc820d" stroke-width="3" stroke-dasharray="4 7"/>
            <path d="M120 13h12m-12 7h12m-12 5h12m-12 7h8m-8 6h6m-6 8h6m-6 6h8m-8 7h12m-12 8h12" stroke="#fff3bc" stroke-width="3"/>
          </g>
          <g transform="translate(123 60) rotate(-11)">
            <path d="M13 3H168Q181 3 181 16V42a13 13 0 0 0 0 26V94Q181 107 168 107H13Q0 107 0 94V68a13 13 0 0 0 0-26V16Q0 3 13 3Z" fill="#4030bb" stroke="#4030bb" stroke-width="5"/>
            <path d="M13 0H168Q181 0 181 13V39a13 13 0 0 0 0 26V91Q181 104 168 104H13Q0 104 0 91V65a13 13 0 0 0 0-26V13Q0 0 13 0Z" fill="#7147f9" stroke="#956dff" stroke-width="2"/>
            <path d="M10 35V14Q10 10 14 10H117M10 69V90Q10 94 14 94H117" stroke="#b397ff" stroke-width="2"/>
            <path d="M132 3V101" stroke="#e3d9ff" stroke-width="3" stroke-dasharray="4 7"/>
            <path d="M145 20h21m-21 7h21m-21 6h21m-21 6h13m-13 8h10m-10 7h10m-10 6h10m-10 8h14m-14 6h21m-21 8h21" stroke="#dfd6ff" stroke-width="3"/>
            <g stroke="white" stroke-width="8">
              <path d="M46 78 89 26"/><circle cx="48" cy="34" r="10"/><circle cx="87" cy="70" r="10"/>
            </g>
          </g>
          <path d="m93 51 7-15m-2 28 13-6m17-28 10 8m235 58 11-13" stroke="#7e63f9" stroke-width="5"/>
          <path d="m97 112-11 5m81-88-4-9m198 15 7-10m15 33 10-1" stroke="#ffab19" stroke-width="5"/>
          <path d="m114 103 7 14 16 2-12 12 3 16-14-8-15 8 3-16-12-12 16-2Z" fill="#ffbc22" stroke="#fff1a3" stroke-width="2"/>
        </g>
        <g v-else>
          <path d="M5 123c83-62 76 7 44-5s12-61 75-65M321 81q56-4 53-40t47-15" stroke="var(--accent)" stroke-width="2" stroke-dasharray="4 6"/>
          <path d="m83 35 80-19-36 56-12-21-18 8 3-15Z" fill="#fff"/>
          <path d="m163 16-48 35-18 8 4-15Z" fill="#86c3ff"/>
          <path d="m97 59 18-8 48-35Z" fill="#2672df"/>
          <!-- Phone and delivery receipts -->
          <g transform="translate(188 24) rotate(9)">
            <rect x="4" y="-3" width="109" height="187" rx="21" fill="#0b756e"/>
            <rect width="106" height="184" rx="19" fill="#093d47" stroke="#0e5259" stroke-width="4"/>
            <rect x="6" y="6" width="94" height="172" rx="14" fill="#e5fff1"/>
            <path d="M6 22Q6 6 22 6H84Q100 6 100 22V45H6Z" fill="#03a87c"/>
            <rect x="34" y="3" width="38" height="10" rx="5" fill="#093d47"/>
            <circle cx="25" cy="28" r="10" fill="#6aeaba"/>
            <path d="M42 25h39m-39 7h21" stroke="white" stroke-width="3"/>
            <path d="M15 112H91V136H20Q15 136 15 131Z" fill="#a7efc3"/>
            <path d="M26 121H71m-45 6h29" stroke="#36b78b" stroke-width="3"/>
            <path d="m70 129 3 3 5-6m-2 3 3 3 5-6" stroke="#2373ef" stroke-width="2"/>
          </g>
          <g transform="translate(115 79) rotate(-8)">
            <path d="M0 14Q0 0 14 0H79Q93 0 93 14V39Q93 53 79 53H25L6 66V50Q0 47 0 39Z" fill="#87cfbe"/>
            <path d="M0 10Q0-4 14-4H79Q93-4 93 10V35Q93 49 79 49H25L6 62V46Q0 43 0 35Z" fill="white"/>
            <circle cx="27" cy="23" r="5" fill="#41d199"/><circle cx="46" cy="23" r="5" fill="#10af80"/><circle cx="65" cy="23" r="5" fill="#007c66"/>
          </g>
          <g transform="translate(241 56) rotate(-7)">
            <rect x="1" y="5" width="94" height="75" rx="24" fill="#048b65"/>
            <path d="M24 0H70Q94 0 94 24V52Q94 65 85 71V90L62 76H24Q0 76 0 52V24Q0 0 24 0" fill="#12c874"/>
            <g transform="translate(23 13)" color="#fff"><WhatsappIcon :size="49"/></g>
          </g>
          <path d="m313 33 6-11m5 15 13-7m-6 17 13-1" stroke="#ffac14" stroke-width="4"/>
          <path d="m121 146 5-7m5 13 11-3" stroke="#068b79" stroke-width="4"/>
        </g>
        <path d="M367 165q-19-34-1-45 8-5 13 8-2-25 10-32 20-10 12 35 11-13 20-9 7 3 8 13V170H364Z" fill="var(--accent)"/>
        <path d="M299 170q27-29 57-14 14-29 32-8 30-23 44-6v30Z" fill="var(--shade)"/>
        <g transform="translate(335 143) rotate(27)">
          <circle r="23" fill="#c4ed37"/>
          <path d="M-18-14q24 14 0 28m36-28q-24 14 0 28" stroke="white" stroke-width="3"/>
        </g>
      </svg>
    </div>
  </header>
</template>

<style scoped>
.marketing-banner {
  --sky:#dcf8ee; --hills:#c0f2dd; --ridge:#99e8cc; --court:#6ddcb4; --accent:#27b58e; --shade:#08786e;
  --ink:#10463e; --sub:#2a6158; --action:#00775e; --hover:#005e4b;
  position:relative; isolation:isolate; display:grid; align-content:center; justify-items:start;
  padding:23px 28px; min-height:170px; margin-bottom:18px; gap:7px;
  background:var(--sky); border:1px solid color-mix(in srgb,var(--accent) 25%,var(--sky)); border-radius:20px;
}
.marketing-banner.promo {
  --sky:#f0ebff; --hills:#e5ddff; --ridge:#d5c6ff; --court:#c8b5fd; --accent:#9771ef; --shade:#543bb6;
  --ink:#332664; --sub:#5a5182; --action:#6138d7; --hover:#5024bc;
}
html.adm-dark .marketing-banner {
  --sky:#0d3435; --hills:#134645; --ridge:#195953; --court:#23746a; --accent:#20ae8a; --shade:#075859;
  --ink:#f2fffd; --sub:#b7dcd6; --action:#087b62; --hover:#056853;
}
html.adm-dark .marketing-banner.promo {
  --sky:#29254d; --hills:#342e61; --ridge:#43387b; --court:#54458a; --accent:#9276ee; --shade:#4834a1;
  --ink:#f7f3ff; --sub:#d0c6ef; --action:#6a44e8; --hover:#5b36ce;
}
h1 { font-size:31px; font-weight:750; line-height:1.15; letter-spacing:-.035em; color:var(--ink); margin:0; }
.summary { color:var(--sub); font-size:14px; line-height:1.45; max-width:57%; overflow-wrap:anywhere; }
.actions { margin-top:8px; display:flex; gap:10px; flex-wrap:wrap; }
.actions:empty { display:none; }
.actions :deep(.btn-primary) { background:var(--action); color:#fff; border-color:transparent; font-weight:650; gap:7px; border-radius:10px; min-height:40px; padding-inline:16px; }
.actions :deep(.btn-primary:not(:disabled):hover) { background:var(--hover); }
.scene { position:absolute; inset:0; border-radius:inherit; overflow:hidden; z-index:-1; pointer-events:none; }
.scene > svg { position:absolute; inset-inline-end:0; bottom:0; width:min(43%,435px); mask-image:linear-gradient(to right,transparent,#000 16%); }
.scene:dir(rtl) > svg { transform:scaleX(-1); }
@media(max-width:1050px) {
  .marketing-banner { padding:20px; min-height:150px; }
  h1 { font-size:27px; }
}
@media(max-width:700px) {
  .marketing-banner { border-radius:16px; padding:17px; gap:6px; margin-bottom:12px; }
  h1 { font-size:24px; }
  .summary { max-width:53%; font-size:13px; }
  .actions { margin-top:5px; }
  .scene > svg { width:min(65%,320px); inset-inline-end:-6%; }
}
@media(max-width:485px) {
  .marketing-banner { padding:16px; min-height:146px; }
  .scene > svg { width:min(72%,265px); inset-inline-end:-12%; mask-image:linear-gradient(to right,transparent,#000 25%); }
  .summary { max-width:53%; }
  .actions :deep(.btn-primary) { padding-inline:11px; font-size:13px; }
}
@media(max-width:365px) {
  .marketing-banner { padding:13px; }
  .scene > svg { width:64%; }
  .summary { max-width:63%; }
  .actions :deep(.btn-primary) { padding-inline:9px; font-size:12px; }
}
</style>
