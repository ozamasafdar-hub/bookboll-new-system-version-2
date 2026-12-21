<script setup>
defineProps({
  kind: { type: String, required: true },
  title: { type: String, required: true },
})
</script>

<template>
  <header class="catalog-banner" :class="kind">
    <div class="sky">
      <h1>{{ title }}</h1>
      <div class="scene" aria-hidden="true">
        <svg viewBox="0 0 444 160" fill="none" preserveAspectRatio="xMaxYMax meet">
          <defs>
            <linearGradient id="cb-sea" x1="0" y1="0" x2=".6" y2="1">
              <stop stop-color="#48c8ff"/><stop offset=".54" stop-color="#2672fd"/><stop offset="1" stop-color="#1245c4"/>
            </linearGradient>
            <linearGradient id="cb-card" x1="0" y1="0" x2=".9" y2="1">
              <stop stop-color="#a680ff"/><stop offset=".62" stop-color="#6f41e2"/><stop offset="1" stop-color="#4820ae"/>
            </linearGradient>
            <linearGradient id="cb-pin" x1="0" y1="0" x2=".65" y2="1">
              <stop stop-color="#ff9672"/><stop offset=".62" stop-color="#ff5540"/><stop offset="1" stop-color="#e52b50"/>
            </linearGradient>
            <clipPath id="cb-earth"><circle cx="247" cy="86" r="67"/></clipPath>
            <pattern id="cb-mesh" width="5" height="5" patternUnits="userSpaceOnUse">
              <path d="M0 5V0H5" stroke="#b0ecff" stroke-width="1.5"/>
            </pattern>
          </defs>
          <!-- The same city seen beyond each part of the sports district. -->
          <circle cx="383" cy="73" r="40" fill="#ffdb78"/>
          <path d="M55 68q5-10 18-9a20 20 0 0 1 36 0q14-2 18 9zm295-8q2-8 12-8 11-20 27 0 10-1 13 8z" fill="#fff" opacity=".84"/>
          <g stroke-linecap="round" stroke-linejoin="round">
            <path d="M147 40q5-2 10 4 3-7 10-7m7-10q5-1 7 3 2-5 7-5" stroke="var(--bird)" stroke-width="2"/>
            <path d="M0 140 92 89l24 11 30-19 72 23 83-18 25 18 64-29 54 10v75H0Z" fill="var(--ridge)" />
            <path d="M44 136v-23h21V88h22v30h16V77h19v26h14V61l14-5v47h10V84h22v40h148V80h27v20h17V72h15v31h18V64h21v27h16v69Z" fill="var(--skyline)" />
            <path d="M110 82v27m32-42v19m272-14v24m6-24v12" stroke="var(--ridge)" stroke-width="3"/>
            <path d="M8 160q57-53 156-42 113 18 208-6 40-10 72-9v57" fill="#43c4a6"/>
            <path d="M52 160q120-41 250-31 90 9 142-19v50Z" fill="#078b81"/>
            <g v-if="kind==='markets'">
              <circle cx="247" cy="86" r="69" fill="url(#cb-sea)" stroke="#f6fdff" stroke-width="3"/>
              <g clip-path="url(#cb-earth)">
                <g stroke="#c4f6ff" stroke-width="1.2" opacity=".45">
                  <ellipse cx="247" cy="86" rx="39" ry="67"/><ellipse cx="247" cy="86" rx="67" ry="26"/>
                  <path d="M180 86h134M247 19v134M186 59q54-47 122 0m-122 54q54 47 122 0"/>
                </g>
                <path d="m180 70 15-33 12-5 15 8 12-7 5 9-13 5-3 10-14 3-3 10-8 2-2 8 10 11-4-9 8 1 5 11 15 4 12 12-10 13-4 13-12 8-3-18-9-10 2-15-16-11zM245 22l17 3-11 13-8-2-4-11Z" fill="#8eeab1"/>
                <path d="m266 27-7 19 6 4-2 7-9 4-3 9 15-4 11 8-9 1-13-3-10 7-5 17 13 7 10-1 2 12 10 14 11-11 2-16 11-8-13-14 13 8 5-6 8 12 6-42-27-26Z" fill="#5ce0a4"/>
                <path d="M283 15q59 96-75 120l75 41 65-50-16-95Z" fill="#073490" opacity=".23"/>
              </g>
              <path d="M156 95c-35 9-40 31-19 36 44 13 202-29 221-63 7-12-12-19-32-17" stroke="#fff" stroke-width="2.6" stroke-dasharray="6 6"/>
              <g transform="translate(143 84) scale(.74)">
                <path d="M0 25s-25-26-25-44a25 25 0 1 1 50 0C25-1 0 25 0 25Z" fill="#ffbb24" stroke="white" stroke-width="3.5"/>
                <circle cy="-18" r="10" fill="white"/>
              </g>
              <g transform="translate(306 63)">
                <ellipse cy="33" rx="21" ry="5" fill="#0d2e92" opacity=".38"/>
                <ellipse cy="31" rx="16" ry="4" stroke="white" stroke-width="2"/>
                <path d="M0 31S-32-2-32-20a32 32 0 0 1 64 0C32-2 0 31 0 31Z" stroke="white" stroke-width="3" fill="url(#cb-pin)"/>
                <circle cy="-20" r="13" fill="white"/>
                <path d="M-25-24a25 25 0 0 1 14-18" stroke="#ffc6a4" stroke-width="4"/>
              </g>
            </g>
            <g v-else>
              <path d="M127 109V60m260 49V60" stroke="#19519c" stroke-width="4"/>
              <path d="M114 52h26v12h-26zm260 0h26v12h-26z" fill="#fff" stroke="#19519c" stroke-width="2.5"/>
              <path d="M115 58h24m236 0h24m-277-6v12m9-12v12m251-12v12m9-12v12" stroke="#19519c" stroke-width="2"/>
              <path d="m66 132 95-48h183l89 41v14H66Z" fill="#326cf0" stroke="white" stroke-width="3"/>
              <path d="m70 134 98-38h172l93 32" stroke="#113c98" stroke-width="12"/>
              <path d="m70 138 95-35h178l90 30" stroke="white" stroke-width="3"/>
              <path d="M54 160l112-55h176l97 55" fill="#06a582"/>
              <path d="M97 160l83-50h149l72 50" fill="#1bb99c" stroke="white" stroke-width="2"/>
              <path d="m178 111-49 49m198-49 38 49m-113-49-4 49m-97-32h204" stroke="#fff" stroke-width="2"/>
              <g v-if="kind==='venues'">
                <path d="M147 110h201v23H147Z" fill="#083785" opacity=".9"/>
                <path d="M147 111h201v23H147Z" fill="url(#cb-mesh)"/>
                <path d="M147 109h201" stroke="white" stroke-width="4"/>
                <path d="M147 108v28m201-28v28" stroke="#112e67" stroke-width="5"/>
                <ellipse cx="243" cy="139" rx="55" ry="7" fill="#006062" opacity=".5"/>
                <g transform="translate(226 70) rotate(21)">
                  <path d="m-20 33 20 35 20-35" stroke="#183f9c" stroke-width="6"/>
                  <path d="M0 63v25" stroke="#123574" stroke-width="12"/>
                  <path d="M0 65v20" stroke="#ffbb49" stroke-width="9" stroke-dasharray="1 6"/>
                  <ellipse rx="38" ry="49" fill="#153880" stroke="#fff" stroke-width="3"/>
                  <ellipse rx="34" ry="45" fill="url(#cb-sea)" stroke="#3768ff" stroke-width="5"/>
                  <ellipse rx="32" ry="43" fill="url(#cb-mesh)" stroke="#fff" stroke-width="2"/>
                </g>
                <g transform="translate(290 110) rotate(-22)">
                  <circle r="32" fill="#c5ef32" stroke="#fff" stroke-width="3"/>
                  <path d="M-31-4Q-20 31 19 24q15-12 12-28Q19 21-31-4" fill="#9bd720"/>
                  <path d="M-18-25q27 21-5 46m54-23Q7 2 6 30" stroke="white" stroke-width="4"/>
                </g>
                <path d="m289 60 8-14m7 20 17-12m-10 25 15-2" stroke="#ffaa22" stroke-width="4"/>
              </g>
              <g v-else>
                <ellipse cx="259" cy="144" rx="88" ry="8" fill="#005452" opacity=".45"/>
                <g transform="translate(191 19) rotate(10)">
                  <rect width="147" height="90" rx="14" fill="url(#cb-sea)" stroke="#fff" stroke-width="3"/>
                  <path d="M5 21h137" stroke="#bfe7ff" stroke-width="8"/>
                </g>
                <g transform="translate(164 55) rotate(-8)">
                  <rect width="149" height="93" rx="14" fill="url(#cb-card)" stroke="#fff" stroke-width="3"/>
                  <path d="M105 4v85" stroke="#ded4ff" stroke-dasharray="4 6" stroke-width="2"/>
                  <path d="M16 69h43m-43 9h62" stroke="#ebe4ff" stroke-width="4"/>
                  <circle cx="34" cy="34" r="19" fill="#e1d5ff"/>
                  <path d="m34 20 4 9 10 1-8 7 2 10-8-6-9 6 3-10-8-7 10-1Z" fill="#663bc9"/>
                  <path d="M117 20v48m6-48v48m8-48v48m6-48v48" stroke="white" stroke-width="3"/>
                </g>
                <circle cx="310" cy="107" r="35" fill="#ffbc27" stroke="white" stroke-width="3"/>
                <circle cx="310" cy="107" r="28" fill="#ffe775" stroke="#ea910c" stroke-width="2"/>
                <path d="m310 87 6 13 15 1-12 10 4 15-13-8-13 8 4-15-12-10 15-1Z" fill="#f79610"/>
                <path d="m342 64 10-11m-1 23 14-4" stroke="#ffae26" stroke-width="4"/>
              </g>
            </g>
            <path d="M73 160c-18-12-14-45 7-31-9-44 22-49 24-7 19-3 20 28 28 38zm305 0c1-22 11-32 22-31-4-41 22-56 25-17 14-29 25-25 29-18v66Z" fill="#0ca18e"/>
            <path d="M30 160q7-21 30-10 12-31 39-6 21-2 24 16zm311 0q14-20 37-11 10-23 34-12 0-21 32-22v45Z" fill="#016869"/>
            <path d="m85 159-5-14m33 14-8-6m304 6 11-13m10 12 10-2" stroke="#6cdb9d" stroke-width="3"/>
          </g>
        </svg>
      </div>
    </div>
    <div v-if="$slots.summary" class="summary"><slot name="summary"/></div>
    <div v-if="$slots.actions" class="actions"><slot name="actions"/></div>
  </header>
</template>

<style scoped>
.catalog-banner {
  --sky:#e4f0ff; --ridge:#cbdfff; --skyline:#a8ccfa; --bird:#588cd6;
  display:flex; flex-direction:column; align-items:flex-start; justify-content:center;
  min-height:156px; padding:24px 28px; gap:15px; position:relative; margin-bottom:20px;
  background:var(--sky); border:1px solid color-mix(in srgb,var(--skyline) 56%,var(--sky)); border-radius:20px;
}
.memberships { --sky:#eeeaff; --ridge:#d8d0fd; --skyline:#bdb2f2; --bird:#896ee4; }
.markets { --sky:#dff5f7; --ridge:#c4ebee; --skyline:#99d7dd; --bird:#3693a3; gap:9px; }
html.adm-dark .catalog-banner { --sky:#132b50; --ridge:#203b62; --skyline:#2a5286; --bird:#7fa2e2; }
html.adm-dark .catalog-banner.memberships { --sky:#26234e; --ridge:#363068; --skyline:#53468a; --bird:#aea3fe; }
html.adm-dark .catalog-banner.markets { --sky:#0f303f; --ridge:#144055; --skyline:#246179; --bird:#77c6da; }
.sky h1 { position:relative; z-index:1; margin:0; color:var(--text); font-size:30px; font-weight:750; letter-spacing:-.035em; line-height:1.16; }
.scene { position:absolute; inset:0; border-radius:19px; overflow:hidden; pointer-events:none; }
.scene svg { position:absolute; inset-inline-end:0; bottom:0; height:100%; max-width:52%; mask-image:linear-gradient(to right, transparent, black 24%); }
.scene:dir(rtl) svg { transform:scaleX(-1); }
.summary, .actions { position:relative; max-width:100%; display:flex; align-items:center; flex-wrap:wrap; gap:10px; font-size:14px; color:var(--text-muted); }
@media(max-width:1030px) {
  .catalog-banner { padding:20px; min-height:141px; }
  .sky h1 { font-size:27px; }
}
@media(max-width:810px) {
  .catalog-banner { gap:14px; padding:16px; border-radius:16px; min-height:0; }
  .sky { display:flex; align-items:center; min-height:64px; position:relative; width:100%; }
  .sky h1 { max-width:53%; font-size:24px; }
  .scene { inset:-16px -16px -14px; border-radius:15px 15px 0 0; }
  .scene svg { max-width:none; inset-inline-end:-30px; height:min(100%,26vw); }
  .summary { width:100%; }
  .markets { flex-direction:row; gap:12px; flex-wrap:wrap; align-items:center; }
  .markets .summary { width:auto; flex:1; min-width:0; }
}
@media(max-width:380px) {
  .sky h1 { font-size:21px; }
  .catalog-banner { padding-inline:12px; }
  .scene { inset-inline:-12px; }
}
</style>
