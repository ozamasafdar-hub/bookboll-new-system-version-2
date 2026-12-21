<script setup>
defineProps({
  title: { type: String, required: true },
  variant: { type: String, required: true },
})
</script>

<template>
  <header class="review-banner" :class="variant">
    <div class="review-sky">
      <h1>{{ title }}</h1>
      <div class="review-scene" aria-hidden="true">
      <svg class="review-art" viewBox="0 0 480 164" fill="none" aria-hidden="true">
        <defs>
          <linearGradient id="rb-blue" x1="0" y1="0" x2=".75" y2="1">
            <stop stop-color="#5b9eff"/><stop offset=".5" stop-color="#306aff"/><stop offset="1" stop-color="#163ec7"/>
          </linearGradient>
          <linearGradient id="rb-teal" x1=".1" y1="0" x2=".7" y2="1">
            <stop stop-color="#4be1b2"/><stop offset="1" stop-color="#009c82"/>
          </linearGradient>
          <linearGradient id="rb-paper" x2=".4" y2="1">
            <stop stop-color="#fff"/><stop offset="1" stop-color="#cde2ff"/>
          </linearGradient>
          <g id="rb-light">
            <path d="M0 55V0" stroke="#5b87ce" stroke-width="4"/>
            <rect x="-18" y="-7" width="36" height="15" rx="3" fill="#254b91"/>
            <path d="M-14-2H16M-14 3H16" stroke="#fffbd7" stroke-width="3" stroke-dasharray="4 2"/>
          </g>
          <path id="rb-spark" d="M0-9Q1-1 7 0Q1 1 0 9Q-1 1-7 0Q-1-1 0-9Z"/>
          <g id="rb-tree">
            <ellipse cy="-17" rx="10" ry="23" fill="#43cbb0"/>
            <path d="M0-40Q12-35 10-14T0 6Z" fill="#119e8f"/>
            <path d="M0-20V16" stroke="#187d84" stroke-width="2"/>
          </g>
        </defs>
        <!-- The floodlit stands and turf sit behind the work of each review team. -->
        <g class="stands">
          <circle cx="400" cy="69" r="39" fill="#ffda77"/>
          <path d="M63 57q2-8 13-8a17 17 0 0131 1q15-3 17 7ZM364 42q2-9 16-8a17 17 0 0131-1q14 0 16 9ZM8 105q1-8 13-8a12 12 0 0122-1q12-1 15 9Z" fill="white"/>
          <path d="M70 88h20V72h15v16h12V60h20v40h9V81h21v40H69ZM385 115V83h23V72h13v18h15V61h10V50h4v11h10v21h20v42Z" fill="#95bffd" opacity=".65"/>
          <path d="M144 31q6-1 9 4 3-6 10-6m-36 12q4 0 6 3 2-4 6-4m193-19q5 0 8 4 3-5 9-5" stroke="#588edb" stroke-width="1.7" stroke-linecap="round"/>
          <use href="#rb-light" transform="translate(171 56) scale(.78)"/>
          <use href="#rb-light" transform="translate(98 79) scale(.55)"/>
          <use href="#rb-light" transform="translate(423 63) scale(.85)"/>
          <path d="M62 128Q265 39 508 106V164H62Z" fill="#709bea"/>
          <path d="M62 132Q265 43 508 110M62 144Q265 63 508 124" stroke="#2850ad" stroke-width="9"/>
          <path d="M62 126Q265 37 508 104M62 139Q265 58 508 119" stroke="#f3faff" stroke-width="3"/>
          <path d="M74 132Q265 49 498 109M74 145Q265 69 498 122" stroke="#b9d5ff" stroke-width="2.7" stroke-dasharray="2 4"/>
          <path d="M20 171Q209 76 493 127V171Z" fill="#119d8c"/>
          <path d="m108 139 29-8-64 35H34Zm71-16 27-4-42 47h-55Zm63-7 32-2-2 52h-64Zm71-2 32 1 37 51h-61Zm75 3 34 2 63 38v9h-38Z" fill="#22b49b"/>
          <path d="M45 164Q241 81 492 129M286 164v-50m-60 15c0-10 121-10 121 0s-121 10-121 0Z" stroke="#d8fcdf" stroke-width="1.6"/>
          <use href="#rb-tree" transform="translate(110 134) scale(.73)"/>
          <use href="#rb-tree" transform="translate(90 141) scale(.93)"/>
          <use href="#rb-tree" transform="translate(461 129) scale(1.24)"/>
          <use href="#rb-tree" transform="translate(441 137) scale(.85)"/>
          <path d="M0 164q0-7 12-9a24 24 0 0131-12q16-27 43-7 24-11 33 10 14-2 18 18ZM408 164q3-20 24-18 11-16 28-9 1-18 24-21v48Z" fill="#43c9a2"/>
          <path d="M47 164q10-18 25-11 11-23 31-4 23-11 37 5 12-3 18 10ZM391 164q5-16 21-10 7-17 27-9 14-13 26-6 4-9 17-8v33Z" fill="#087f7f"/>
        </g>
        <ellipse cx="287" cy="148" rx="91" ry="7" fill="#074a80" opacity=".32"/>
        <g v-if="variant === 'moderation'">
          <!-- Match ball and the referee's shield -->
          <path d="M55 79C99 62 111 123 160 118S209 70 245 78" stroke="currentColor" stroke-width="2" stroke-dasharray="5 6" stroke-linecap="round"/>
          <g transform="translate(248 80) rotate(-12)">
            <rect x="-36" y="-49" width="55" height="78" rx="7" fill="#ff8059"/>
            <rect x="-42" y="-46" width="55" height="75" rx="7" fill="#ffca38"/>
            <path d="M-38 14v-53q0-3 4-3h19" stroke="#fff2a6" stroke-width="3" stroke-linecap="round"/>
          </g>
          <g transform="translate(297 78) rotate(7)">
            <path d="M-56-39Q-27-41 0-60Q28-41 56-39V-5Q56 39 1 68Q-56 42-56-5Z" fill="#15358c" stroke="#143883" stroke-width="3"/>
            <path d="M-57-44Q-27-46 0-65Q28-46 57-44V-9Q57 35 0 62Q-57 35-57-9Z" fill="url(#rb-blue)" stroke="#f0f7ff" stroke-width="4" stroke-linejoin="round"/>
            <path d="M0-57q24 16 50 19v29q0 39-50 63Z" fill="#1844c4" opacity=".6"/>
            <path d="M-49-37Q-21-41 0-56Q21-41 49-37V-9Q49 30 0 54Q-49 30-49-9Z" stroke="#9cd5ff" stroke-width="1.6"/>
            <path d="m-23 0 16 16 33-36" stroke="#183897" stroke-width="13" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="m-23-4 16 16 33-36" stroke="white" stroke-width="13" stroke-linecap="round" stroke-linejoin="round"/>
          </g>
          <g transform="translate(229 111) rotate(-16)">
            <circle r="35" fill="url(#rb-paper)" stroke="#d9edff" stroke-width="2"/>
            <path d="M-34 2Q-16 42 34 5A35 35 0 01-34 2" fill="#90ace1" opacity=".52"/>
            <path d="M-12-7 0-16 13-7 8 7H-7ZM-12-33 0-35 12-33 7-28H-7ZM-34-8-27-15-23-5-29 5-35 2ZM34-8 27-15 23-5 29 5 35 2ZM-26 23-24 14-13 17-10 27-16 31ZM26 23 24 14 13 17 10 27 16 31ZM-7 34 0 31 7 34Z" fill="#153571"/>
            <path d="M0-14v-14M-11-5l-16-2m38 2 16-2M-7 6l-10 14M7 6l10 14M-8-31l-19 17m35-17 19 17M-30 3l6 13M30 3l-6 13M-14 26 0 32l14-6" stroke="#153571" stroke-width="1.6"/>
          </g>
          <path d="m363 21 5-11m2 20 14-6m-13 17 10 2" stroke="#ffb627" stroke-width="4" stroke-linecap="round"/>
        </g>
        <g v-else>
          <!-- A folder of proposals with a marked review sheet -->
          <path d="M59 76c49-11 51 50 102 34s-14-52-10-13 53 12 69-23" stroke="currentColor" stroke-linecap="round" stroke-width="2" stroke-dasharray="5 6"/>
          <g transform="translate(275 84) rotate(-6)">
            <path d="M-77-37q0-8 8-8h40l12 13H55q9 0 9 9v77H-77Z" fill="#173c98"/>
            <rect x="-54" y="-50" width="97" height="103" rx="8" fill="#ffc249" transform="rotate(-12)"/>
            <rect x="-41" y="-69" width="92" height="107" rx="7" fill="url(#rb-paper)" stroke="#aecfff" stroke-width="2" transform="rotate(11)"/>
            <g transform="rotate(11)" stroke-linecap="round" stroke-linejoin="round">
              <path d="M-25-54H4" stroke="#2553ab" stroke-width="5"/>
              <path d="M-25-36l4 4 7-8m-11 21 4 4 7-8m-11 21 4 4 7-8" stroke="#04a87b" stroke-width="4"/>
              <path d="M-4-36H32M-4-19H24M-4-2H35" stroke="#9bb7e9" stroke-width="5"/>
            </g>
            <path d="M-79-4q0-8 9-8h48l12 11h68q10 0 10 10l-3 42q0 9-10 9H-64q-10 0-10-9Z" fill="url(#rb-blue)" stroke="#173c98" stroke-width="2"/>
            <path d="M-77-4q0-6 7-6h48L-10 1h66" stroke="#83baff" stroke-width="3" stroke-linecap="round"/>
            <path d="M-54 9h27" stroke="white" stroke-width="5" stroke-linecap="round"/>
          </g>
          <g transform="translate(343 107) rotate(7)">
            <circle cy="4" r="36" fill="#086458"/>
            <circle r="36" fill="url(#rb-teal)" stroke="#f4fffc" stroke-width="3"/>
            <path d="m-16 0 11 11 21-23" stroke="#fff" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/>
          </g>
          <path d="m358 52 7-14m2 21 16-6" stroke="#ffb627" stroke-width="4" stroke-linecap="round"/>
        </g>
        <use href="#rb-spark" x="186" y="28" fill="#ffbd22"/>
        <use href="#rb-spark" x="399" y="97" fill="white"/>
        <use href="#rb-spark" x="174" y="135" fill="#ffe46a"/>
      </svg>
      </div>
    </div>
    <slot />
  </header>
</template>

<style scoped>
.review-banner {
  --sky: #e5f1ff;
  --tab: #204780;
  --sky-edge: #cfe3fc;
  position: relative;
  isolation: isolate;
  container: review-header / inline-size;
  padding: 26px 28px;
  margin-bottom: 20px;
  border: 1px solid var(--sky-edge);
  border-radius: 18px;
  background: var(--sky);
  min-height: 158px;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  justify-content: center;
  gap: 18px;
}
.review-banner.approvals { --sky: #e9edff; --sky-edge: #d7dffa; }
html.adm-dark .review-banner {
  --sky: #162d50;
  --sky-edge: #274570;
  --tab: #d5e5ff;
}
html.adm-dark .review-banner.approvals { --sky: #212d52; }
.review-sky h1 {
  color: #102c52;
  font-size: clamp(26px, 3.4cqi, 32px);
  font-weight: 730;
  letter-spacing: -.04em;
  margin: 0;
  line-height: 1.15;
}
html.adm-dark .review-sky h1 { color: #f3f7ff; }
.review-scene { position: absolute; inset: 0; z-index: -1; overflow: hidden; }
.review-art {
  position: absolute;
  height: 100%;
  width: auto;
  inset-block-end: 0;
  inset-inline-end: 0;
  color: #6797df;
  pointer-events: none;
  mask-image: linear-gradient(to right, transparent, black 22%);
}
html.adm-dark .stands { opacity: .67; }
html[dir="rtl"] .review-art { transform: scaleX(-1); }
.review-banner :deep(nav) {
  align-self: flex-start;
  display: flex;
  max-width: 100%;
  gap: 5px;
  padding: 4px;
  border-radius: 13px;
  background: color-mix(in srgb, var(--surface) 74%, transparent);
  border: 1px solid color-mix(in srgb, var(--tab) 10%, transparent);
}
.review-banner :deep(nav button) {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  min-height: 39px;
  font: inherit;
  font-size: 14px;
  font-weight: 600;
  line-height: 1.2;
  gap: 8px;
  padding: 8px 15px;
  border: 0;
  border-radius: 9px;
  cursor: pointer;
  background: transparent;
  color: var(--tab);
}
.review-banner :deep(nav b) { font-weight: inherit; }
.review-banner :deep(nav button:hover) { background: var(--sky); }
.review-banner :deep(nav button span) {
  display: grid;
  place-items: center;
  border-radius: 7px;
  padding: 1px 6px;
  min-width: 21px;
  min-height: 21px;
  background: var(--sky);
  font-size: 12px;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
}
.review-banner :deep(nav button[aria-current="page"]) {
  background: #225deb;
  color: #fff;
  box-shadow: 0 2px 4px #0e46bb30;
}
.review-banner :deep(nav button[aria-current="page"] span) { background: #ffffff30; }
.review-banner :deep(.review-tabs button:nth-child(2):not([aria-current]) svg) { color: var(--warning-ink); }
.review-banner :deep(.review-tabs button:nth-child(2):not([aria-current]) span) { color: var(--warning-ink); background: var(--warning-bg); }
@container review-header (max-width: 965px) {
  .review-art { max-width: 48%; height: auto; }
}
@container review-header (max-width: 890px) {
  .review-banner :deep(nav button) { font-size: 13px; padding-inline: 10px; gap: 6px; }
  .approvals .review-art { max-width: 43%; }
}
@container review-header (max-width: 745px) {
  .review-sky { position: relative; min-height: 65px; display: flex; align-items: center; }
  .review-scene { inset: -16px -16px -16px; }
  .review-art, .approvals .review-art { max-width: none; height: 100%; width: auto; }
  .review-banner :deep(nav) { align-self: stretch; }
  .review-banner :deep(nav button) { flex: auto; }
}
@container review-header (max-width: 555px) {
  .review-sky h1 { font-size: 25px; max-width: 52%; }
  .review-scene { inset: -12px -12px -16px; }
  .review-art, .approvals .review-art { inset-inline-end: -34px; }
  .review-banner :deep(nav) { gap: 2px; }
  .review-banner :deep(nav button) { min-height: 42px; padding-inline: 5px; font-size: 12px; gap: 5px; }
  .review-banner :deep(.review-tabs button) { display: grid; grid-template-columns: auto auto; align-content: center; padding: 6px 4px; }
  .review-banner :deep(.review-tabs b) { grid-row: 2; grid-column: 1 / -1; }
  .review-banner :deep(.review-tabs svg) { justify-self: end; }
  .review-banner :deep(.review-tabs span) { justify-self: start; }
}
@container review-header (max-width: 340px) {
  .review-art, .approvals .review-art { height: 90px; inset-inline-end: -46px; mask-image: linear-gradient(to right,transparent 22%,black 44%); }
  .review-sky h1 { font-size: 22px; }
  .review-banner :deep(nav button) { gap: 4px; font-size: 11.5px; }
}
@container review-header (max-width: 295px) {
  .review-art, .approvals .review-art { height: 80px; mask-image: linear-gradient(to right,transparent 27%,black 45%); }
  .review-sky h1 { font-size: 20px; }
}
@media (max-width: 850px) {
  .review-banner { padding: 16px; gap: 16px; border-radius: 15px; margin-bottom: 14px; }
}
@media (max-width: 440px) {
  .review-banner { padding: 12px; }
  .review-sky h1 { padding-inline-start: 4px; }
}
</style>
