<script setup>
defineProps({
  kind: { type: String, required: true },
  title: { type: String, required: true },
  summary: { type: String, required: true },
})
</script>

<template>
  <header class="ops-banner" :class="kind">
    <div class="ops-copy">
      <h1>{{ title }}</h1>
      <p>{{ summary }}</p>
      <div class="ops-art" aria-hidden="true">
        <svg viewBox="0 0 476 176" fill="none" stroke-linecap="round" stroke-linejoin="round" focusable="false">
          <defs>
            <linearGradient id="ob-blue" x1="0" y1="0" x2="0.7" y2="1">
              <stop stop-color="#41a3ff"/><stop offset="1" stop-color="#2256ed"/>
            </linearGradient>
            <linearGradient id="ob-violet" x1="0" y1="0" x2=".65" y2="1">
              <stop stop-color="#996aff"/><stop offset="1" stop-color="#5931db"/>
            </linearGradient>
            <linearGradient id="ob-green" x1="0" y1="0" x2=".4" y2="1">
              <stop stop-color="#26e4b4"/><stop offset="1" stop-color="#00a180"/>
            </linearGradient>
            <g id="ob-light">
              <path d="M0 0v54" stroke="var(--light)" stroke-width="4"/>
              <rect x="-15" y="-9" width="30" height="15" rx="3" fill="var(--light)"/>
              <path d="M-10-4h21M-10 1h21" stroke="#fff" stroke-dasharray="1 4" stroke-width="2.7"/>
            </g>
            <g id="ob-ball">
              <circle r="20" fill="#d3f532"/>
              <path d="M-18 8A20 20 0 0 0 19-6Q20 17-18 8" fill="#a5d81c"/>
              <path d="M-16-12q20 12 0 24m32-24q-20 12 0 24" stroke="#fff" stroke-width="2.8"/>
            </g>
          </defs>

          <!-- Grandstands, the floodlights and the bend of the running track. -->
          <g class="grounds">
            <circle cx="394" cy="70" r="37" fill="#fed976"/>
            <path d="M38 73q3-7 14-7 10-19 26-5 10-5 15 6 12 0 14 6zm298-25q2-7 11-6 9-17 22-2 13 0 14 8z" fill="#fff" opacity=".83"/>
            <path d="M56 44q5-1 9 4 4-7 10-6m10-9q4-1 7 3 3-5 8-5" stroke="var(--light)" stroke-width="2"/>
            <path d="M0 140 83 85l47 18 80-51 56 44 66-25 34 11 68-25 42 16v103H0Z" fill="var(--ridge)"/>
            <use href="#ob-light" transform="translate(137 64) scale(.83)"/>
            <use href="#ob-light" transform="translate(431 53)"/>
            <path d="M31 158Q160 88 287 105T476 72V141L350 163Z" fill="var(--light)"/>
            <path d="M59 144Q149 91 287 101T476 68L476 82Q440 129 292 115T59 144Z" fill="var(--seats)"/>
            <path d="M77 136Q158 95 292 106T476 73M100 137Q180 102 292 114T476 85" stroke="#fff" stroke-width="2.5" opacity=".88"/>
            <path d="M0 176Q89 111 259 125T476 104V176Z" fill="var(--track)"/>
            <path d="M20 176Q96 120 251 132T476 113M55 176Q126 130 242 140T476 123" stroke="#fff" opacity=".78" stroke-width="2"/>
            <path d="M91 176q58-35 174-25t211-11v36Z" fill="#20c29d"/>
            <path d="M124 176q59-24 134-18t218-5v23Z" fill="#0c9986"/>
            <path d="M477 176H376q12-22 36-14-2-27 19-29-6-40 19-42 11 0 12 23 8-9 15-6Z" fill="#087874"/>
            <path d="M418 176q1-16 26-15-6-32 15-32 7-1 9 11l8-3v39Z" fill="#16af88"/>
          </g>
          <ellipse cx="269" cy="153" rx="130" ry="10" fill="var(--shadow)" opacity=".25"/>

          <g v-if="kind === 'analytics'">
            <!-- Three-dimensional columns, with the final rally rising above the chart. -->
            <path d="M155 114l11-7h34l-11 7Z" fill="#78d4ff"/>
            <path d="M189 114l11-7v35l-11 7Z" fill="#224ac1"/>
            <path d="M155 114h34v35h-34Z" fill="url(#ob-blue)"/>
            <path d="M208 84l11-7h34l-11 7Z" fill="#88f9d6"/>
            <path d="M242 84l11-7v58l-11 7Z" fill="#057d6d"/>
            <path d="M208 84h34v65h-34Z" fill="url(#ob-green)"/>
            <path d="M261 99l11-7h34l-11 7Z" fill="#cdb9ff"/>
            <path d="M295 99l11-7v43l-11 7Z" fill="#4724ac"/>
            <path d="M261 99h34v50h-34Z" fill="url(#ob-violet)"/>
            <path d="M314 63l11-7h34l-11 7Z" fill="#78d4ff"/>
            <path d="M348 63l11-7v86l-11 7Z" fill="#224ac1"/>
            <path d="M314 63h34v86h-34Z" fill="url(#ob-blue)"/>
            <path d="m106 125 70-37 51-35 51 18 68-43" stroke="#fff" stroke-width="10"/>
            <path d="m106 125 70-37 51-35 51 18 68-43" stroke="#1c59e9" stroke-width="5"/>
            <g fill="#fff" stroke="#1c59e9" stroke-width="4">
              <circle cx="176" cy="88" r="7"/><circle cx="227" cy="53" r="7"/><circle cx="278" cy="71" r="7"/>
            </g>
            <circle cx="346" cy="28" r="22.5" fill="#fff"/>
            <use href="#ob-ball" transform="translate(346 28) rotate(33)"/>
            <path d="m372 18 12-5m-10 14 9 1m-71-7-11-5" stroke="#ffaf18" stroke-width="4"/>
            <path d="M103 90q21-6 26-20" stroke="var(--light)" stroke-width="3" stroke-dasharray="2 7"/>
            <path d="M146 38q12-1 13-13 2 12 14 13-12 2-14 14-1-12-13-14Z" fill="#ffba19"/>
          </g>

          <g v-else-if="kind === 'bookings'">
            <g transform="rotate(-8 241 95)">
              <rect x="162" y="36" width="164" height="116" rx="16" fill="#1a45b4"/>
              <rect x="158" y="30" width="164" height="116" rx="16" fill="white" stroke="#3771ec" stroke-width="3"/>
              <path d="M158 61V46q0-16 16-16h132q16 0 16 16v15Z" fill="url(#ob-blue)"/>
              <path d="M181 26v17m39-17v17m39-17v17m39-17v17" stroke="#103a9b" stroke-width="10"/>
              <path d="M180 24v16m39-16v16m39-16v16m39-16v16" stroke="#8ecbff" stroke-width="6"/>
              <path d="M179 79h12m20 0h12m20 0h12m20 0h12m-108 22h12m20 0h12m-44 22h12m20 0h12m20 0h12m20 0h12" stroke="#caddff" stroke-width="12"/>
              <rect x="237" y="90" width="25" height="22" rx="5" fill="url(#ob-green)"/>
              <path d="m243 101 4 4 8-8" stroke="#fff" stroke-width="3.5"/>
            </g>
            <!-- A brass stopwatch marks the reserved slot. -->
            <g transform="translate(336 115) rotate(14)">
              <path d="M0-40v-9m27 17 5-6" stroke="#ae5508" stroke-width="8"/>
              <rect x="-11" y="-55" width="22" height="10" rx="3" fill="#ffae19"/>
              <rect x="25" y="-42" width="14" height="8" rx="3" fill="#ffae19" transform="rotate(39 32 -38)"/>
              <circle cy="3" r="42" fill="#dc7520"/>
              <circle r="42" fill="#ffb719"/>
              <circle r="35" fill="#fff" stroke="#fa9214" stroke-width="2"/>
              <path d="M0-29v4m29 25h-4M0 29v-4M-29 0h4" stroke="#a3bfe6" stroke-width="3"/>
              <path d="M0-19V0L15 6" stroke="#17448f" stroke-width="5"/>
              <circle r="5" fill="#215deb"/>
            </g>
            <use href="#ob-ball" transform="translate(155 134) rotate(-36)"/>
            <path d="m129 35 12 9m-5 10-9-2m226-19 9-10m-4 23 14-4" stroke="#ffab18" stroke-width="4"/>
            <path d="M67 97q34-12 51 9" stroke="var(--light)" stroke-width="2.5" stroke-dasharray="3 7"/>
          </g>

          <g v-else>
            <!-- A club pass with a two-tone woven strap and a gold member seal. -->
            <g transform="rotate(9 255 96)">
              <path d="M201-22 242 55h26l-42-77Z" fill="#6643d9"/>
              <path d="m216-17 34 65" stroke="#916ef9" stroke-width="4"/>
              <path d="M309-22 267 55h-26l42-77Z" fill="#8b60ff"/>
              <path d="m299-19-38 67" stroke="#b696fe" stroke-width="5"/>
              <rect x="170" y="50" width="174" height="104" rx="16" fill="#4122ac"/>
              <rect x="168" y="45" width="174" height="104" rx="16" fill="url(#ob-violet)"/>
              <path d="M168 120q38-47 97 8l28 21H184q-16 0-16-16Z" fill="#8153ef"/>
              <path d="M168 122q45-24 91 27h-75q-16 0-16-16Z" fill="#a67fff"/>
              <path d="M330 58q-26 21-70 6" stroke="#b399ff" stroke-width="2"/>
              <rect x="233" y="53" width="44" height="8" rx="4" fill="#352278"/>
              <path d="M244 39h22v17h-22Z" fill="#c5d7fa" stroke="white" stroke-width="3"/>
              <rect x="240" y="35" width="30" height="12" rx="4" fill="#f5faff"/>
              <circle cx="207" cy="93" r="22" fill="#ebe6ff"/>
              <circle cx="207" cy="87" r="8" fill="#7550e3"/>
              <path d="M193 107q1-11 14-11t14 11q-14 12-28 0" fill="#7550e3"/>
              <path d="M244 85h66" stroke="#fff" stroke-width="7"/>
              <path d="M244 100h45" stroke="#cfc6ff" stroke-width="5"/>
              <path d="M189 131h92" stroke="#f3f1ff" stroke-width="12" stroke-dasharray="1 3 1 4 3 5 2 4" stroke-linecap="butt"/>
            </g>
            <g transform="translate(342 116) rotate(-12)">
              <circle cy="4" r="33" fill="#d77c1a"/>
              <circle r="33" fill="#ffbd21" stroke="#ffe8a0" stroke-width="3"/>
              <circle r="26" stroke="#fa9611" stroke-width="2.5"/>
              <path d="m0-20 6 13 14 2-10 10 2 14-12-7-12 7 2-14-10-10 14-2Z" fill="#fff6cc"/>
            </g>
            <use href="#ob-ball" transform="translate(145 133) rotate(35) scale(.92)"/>
            <path d="m143 61-11-6m22-5-5-12m203 13 9-14m2 27 12-5" stroke="#ffb316" stroke-width="4"/>
            <path d="M57 98q30-8 50 10" stroke="var(--light)" stroke-width="2.5" stroke-dasharray="3 7"/>
          </g>
        </svg>
      </div>
    </div>
    <div v-if="$slots.actions" class="ops-actions"><slot name="actions" /></div>
  </header>
</template>

<style scoped>
.ops-banner {
  --sky:#e5f1ff; --ridge:#c7e2ff; --light:#73a6ed; --seats:#387ee8; --track:#58b5f6;
  --ink:#112f62; --caption:#38597e; --action:#215bea; --hover:#1246c5; --shadow:#054685;
  position:relative; isolation:isolate; display:flex; flex-direction:column; justify-content:center;
  min-height:168px; padding:23px 28px; border:1px solid color-mix(in srgb,var(--light) 34%,var(--sky));
  border-radius:20px; background:var(--sky); margin-bottom:20px; container-type:inline-size;
}
.ops-banner.analytics {
  --sky:#dcf6f8; --ridge:#b4eaec; --light:#61bacc; --seats:#269eb9; --track:#66d5d9;
  --ink:#0e394b; --caption:#2d5b6e; min-height:148px;
}
.ops-banner.members {
  --sky:#efeaff; --ridge:#dbd0ff; --light:#a28aea; --seats:#7651cf; --track:#aa90f3;
  --ink:#36246c; --caption:#584b7c; --action:#6033da; --hover:#4a20b8; --shadow:#412781;
}
html.adm-dark .ops-banner {
  --sky:#142b50; --ridge:#1d3e6b; --light:#4474ac; --seats:#235498; --track:#367ccc;
  --ink:#f1f7ff; --caption:#bcd3f1; --shadow:#0b143d;
}
html.adm-dark .ops-banner.analytics {
  --sky:#0e3344; --ridge:#16485a; --light:#268699; --seats:#186178; --track:#249ead;
  --ink:#eeffff; --caption:#b4e1e9;
}
html.adm-dark .ops-banner.members {
  --sky:#27254e; --ridge:#3d3876; --light:#6d5fa8; --seats:#523f94; --track:#785ac9;
  --ink:#f7f4ff; --caption:#d0c8f3; --action:#6e44e9; --hover:#5933c7;
}
.ops-copy { border-radius:inherit; }
.ops-copy h1 { margin:0; color:var(--ink); font-size:31px; font-weight:750; line-height:1.13; letter-spacing:-.036em; }
.ops-copy p { margin:7px 0 0; color:var(--caption); font-size:14px; line-height:1.45; }
.ops-copy h1,.ops-copy p,.ops-actions { max-width:57%; overflow-wrap:anywhere; }
.ops-art { pointer-events:none; position:absolute; inset:0; z-index:-1; overflow:hidden; border-radius:inherit; }
.ops-art svg {
  position:absolute; inset-inline-end:0; bottom:0; width:min(44%,454px); max-height:100%;
  mask-image:linear-gradient(to right,transparent,black 23%);
}
.analytics .ops-art svg { width:min(44%,395px); }
.ops-art:dir(rtl) svg { transform:scaleX(-1); }
.ops-actions { margin-top:16px; display:flex; align-items:center; gap:9px; flex-wrap:wrap; }
.ops-actions:empty,.ops-actions:has(> .bk-head-actions:empty) { display:none; }
.ops-actions :deep(.btn) { gap:7px; min-height:42px; padding-inline:16px; border-radius:10px; font-weight:650; }
.ops-actions :deep(.btn-primary) { color:white; background:var(--action); border-color:transparent; }
.ops-actions :deep(.btn-primary:not(:disabled):hover) { background:var(--hover); }
.ops-actions :deep(.btn.report-trigger),.ops-actions :deep(.btn.btn-secondary) {
  color:var(--ink); background:var(--surface); border-color:color-mix(in srgb,var(--light) 47%,var(--sky));
}
.ops-actions :deep(.btn.report-trigger:not(:disabled):hover),.ops-actions :deep(.btn.btn-secondary:not(:disabled):hover) {
  background:color-mix(in srgb,var(--sky) 50%,var(--surface)); border-color:var(--light);
}
.ops-actions :deep(.btn:focus-visible) { outline:3px solid var(--primary); outline-offset:3px; }
@media(max-width:1100px) {
  .ops-banner { padding:20px; min-height:150px; }
  .ops-banner.analytics { min-height:128px; }
}
@media(max-width:700px) {
  .ops-banner,.ops-banner.analytics { min-height:0; padding:16px; border-radius:16px; margin-bottom:14px; }
}
@container (max-width: 860px) {
  .ops-copy h1 { font-size:27px; }
  .ops-actions :deep(.bk-head-actions) { flex-wrap:wrap; }
}
@container (max-width: 620px) {
  .ops-copy { position:relative; min-height:88px; display:flex; flex-direction:column; justify-content:center; }
  .ops-copy h1 { font-size:24px; }
  .ops-copy p { font-size:13px; }
  .ops-copy h1,.ops-copy p { max-width:54%; }
  .ops-art { inset:-16px -16px -5px; }
  .ops-art svg,.analytics .ops-art svg { width:min(73%,330px); inset-inline-end:-10%; bottom:50%; transform:translateY(50%); }
  .ops-art:dir(rtl) svg { transform:translateY(50%) scaleX(-1); }
  .ops-art .grounds { display:none; }
  .ops-actions { max-width:100%; margin-top:13px; }
  .ops-actions :deep(.bk-head-actions) { width:100%; gap:8px; }
  .ops-actions :deep(.btn) { flex:1 1 auto; padding-inline:11px; font-size:13px; }
}
@container (max-width: 360px) {
  .ops-copy h1 { font-size:22px; }
  .ops-copy h1,.ops-copy p { max-width:55%; }
  .ops-art svg,.analytics .ops-art svg { width:74%; inset-inline-end:-11%; }
  .ops-actions :deep(.btn) { padding-inline:8px; font-size:12px; }
}
@container (max-width: 295px) {
  .ops-copy h1 { font-size:19px; }
  .ops-copy p { font-size:12px; }
  .ops-actions :deep(.btn) { padding-inline:6px; gap:5px; }
}
</style>
