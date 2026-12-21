<script setup>
defineProps({ membership: Boolean })
</script>

<template>
  <svg class="listing-scene" viewBox="0 0 410 178" aria-hidden="true" focusable="false" fill="none">
    <circle cx="335" cy="52" r="28" class="sun"/>
    <g class="cloud">
      <path d="M91 54a12 12 0 0 1 11-8 19 19 0 0 1 35-2 12 12 0 0 1 13 10z"/>
      <path d="M290 64a9 9 0 0 1 10-8 15 15 0 0 1 28 0 8 8 0 0 1 9 8z"/>
    </g>
    <g stroke="currentColor" stroke-linecap="round" stroke-width="1.8">
      <path d="M151 29q5 0 7 4 2-4 7-4M170 22q3 0 5 3 2-3 5-3M71 74q4 0 6 3 1-3 5-3"/>
    </g>
    <path class="skyline" d="M26 137v-20h15V97h17v15h8V86h20v13h15V72h5v-5h8v5h5v28h22V78h35v14h104V79h9v8h15v-9h11V67h14v21h17V50h6v-8h7v8h6v37h8V65h21v21h16v64z"/>
    <path fill="#78bcac" d="M0 132q72-60 175-31 94-27 235-7v84H0z"/>
    <path fill="#189889" d="M0 150 122 99l288 1v78H0z"/>
    <g v-for="x in [127,374]" :key="x" :transform="'translate('+x+' 68)'">
      <path d="M0 0v44" stroke="#3765a1" stroke-width="2.8"/>
      <rect x="-11" y="-5" width="22" height="11" rx="2" fill="#31568f"/>
      <path d="M-8-2H8M-8 2H8" stroke="#fff" stroke-dasharray="3 1.4" stroke-width="2.4"/>
    </g>

    <!-- Running lanes curving around the infield -->
    <g v-if="membership">
      <path fill="#33b797" d="m70 178 98-75h43l-70 75zm121 0 39-75h40l11 75zm134 0-34-75h37l77 75z"/>
      <path fill="#437be4" d="M0 178v-26q31-42 162-46-93 9-71 27 21 20 151 17 137-3 168-24v52z"/>
      <path stroke="#d3e5ff" stroke-width="2" d="M410 135C278 183-96 152 130 110M410 146C251 191-105 153 105 114M410 157Q88 205 0 162"/>
    </g>

    <!-- Doubles court, service lines and net -->
    <g v-else>
      <path fill="#437be4" stroke="#f6fcff" stroke-width="2" d="m67 182 95-76h160l95 76z"/>
      <path stroke="#f6fcff" stroke-width="1.7" d="m112 178 68-72m192 72-68-72m-133 10h142m-184 44h226m-113-44v44"/>
      <path fill="#234878" fill-opacity=".55" d="M124 114q118 6 236 0v16H124z"/>
      <path stroke="#234878" stroke-width="1.2" d="M124 120q118 4 236 0m-236 5q118 2 236 0m-236 5h236"/>
      <path d="M124 123h236" stroke="#234878" stroke-width="14" stroke-dasharray="1.2 5"/>
      <path d="M124 114q118 6 236 0" stroke="#fff" stroke-width="2.8"/>
      <path d="M124 112v19m236-19v19" stroke="#234878" stroke-linecap="round" stroke-width="4"/>
    </g>
    <g v-for="(tree,i) in [[42,142,.76],[76,139,1.1],[102,131,.76],[367,166,1.2],[400,154,1.6]]" :key="i" :transform="'translate('+tree[0]+' '+tree[1]+') scale('+tree[2]+')'">
      <path d="M0-24V1" stroke="#145177" stroke-width="3"/>
      <path fill="#17837a" d="M0-7c-17 0-14-33 0-36C11-43 21-7 0-7Z"/>
      <path fill="#3cc599" d="M0-7c-17 0-14-33 0-36 4 10 1 29 0 36Z"/>
    </g>
    <path fill="#116b70" d="M305 178q6-19 25-14 9-19 26-4 19-17 34-4 1-12 20-18v40z"/>
    <path fill="#33b48c" d="M12 178q3-12 18-12 10-19 25-5 19-19 31 0 19-9 28 17zm339 0q5-13 18-9 10-17 25-9 6-7 16-7v25z"/>

    <!-- Club pass on a folded strap -->
    <g v-if="membership">
      <ellipse cx="246" cy="143" rx="42" ry="5" fill="#093968" opacity=".29"/>
      <g transform="translate(246 83) rotate(-10)">
        <path d="M-24-66 0-38l18-28" stroke="#fff" stroke-width="17" stroke-linejoin="round"/>
        <path d="M-24-66 0-38" stroke="#0c776f" stroke-width="11"/>
        <path d="M0-38l18-28" stroke="#28bba2" stroke-width="11"/>
        <rect x="-64" y="-40" width="128" height="85" rx="13" stroke="#fff" stroke-width="3.5" fill="#153f9d"/>
        <rect x="-64" y="-40" width="128" height="80" rx="13" fill="#1c53de"/>
        <path fill="#3975ff" d="M-64 27v-54a13 13 0 0 1 13-13h86Q19 16-44 40h-7a13 13 0 0 1-13-13Z"/>
        <rect x="-13" y="-33" width="26" height="6" rx="3" fill="#143e93"/>
        <path d="M0-45v14" stroke="#fff" stroke-width="7" stroke-linecap="round"/>
        <circle cx="-30" cy="4" r="21" fill="#fff"/>
        <path d="m-30-10 4.4 9.3L-15 .7l-7.7 7.4 1.8 10.2-9.1-5-9.1 5 1.8-10.2L-45 .7l10.6-1.4z" fill="#ffba36"/>
        <path d="M4-7h42M4 5h27" stroke="white" stroke-width="6" stroke-linecap="round"/>
        <path d="M3 22h46" stroke="#bbe6ff" stroke-width="9" stroke-dasharray="2 2 4 3 1 2"/>
      </g>
    </g>

    <!-- Strung racket and a ball just off the strings -->
    <g v-else>
      <ellipse cx="201" cy="147" rx="26" ry="4" fill="#093968" opacity=".32"/>
      <g transform="translate(249 55) rotate(32)" stroke-linecap="round">
        <path d="M-22 25 0 61l22-36M0 61v36" stroke="#fff" stroke-width="11"/>
        <path d="M-22 25 0 61l22-36M0 61v36" stroke="#1749b9" stroke-width="6"/>
        <ellipse rx="31" ry="39" stroke="#fff" stroke-width="12" fill="#cfe7ff"/>
        <path d="M0-36v72M-8-34v68M8-34v68M-16-30v60M16-30v60M-24-19v38M24-19v38M-28 0h56M-27-8h54M-27 8h54M-25-16h50M-25 16h50M-21-24h42M-21 24h42M-13-32h26M-13 32h26" stroke="#669bdc" stroke-width="1.6"/>
        <ellipse rx="31" ry="39" stroke="#1c53de" stroke-width="7"/>
        <path d="M-31 0a31 39 0 0 1 47-33" stroke="#3975ff" stroke-width="7"/>
        <rect x="-6" y="61" width="12" height="38" rx="3" fill="#204677" stroke="#fff" stroke-width="3"/>
        <path d="m-4 73 8-3m-8 11 8-3m-8 11 8-3" stroke="#6d93c1" stroke-width="2.5"/>
      </g>
      <g transform="translate(284 92) rotate(-24)">
        <path d="M-25-6h-13m13 8h-22" stroke="#fff" stroke-width="3" stroke-linecap="round"/>
        <circle r="18" fill="#deef42" stroke="#fff" stroke-width="3"/>
        <path d="M-15 7Q5 19 16-5A17 17 0 0 1-15 7" fill="#afce28"/>
        <path d="M-11-14q14 14 0 28M11-14Q-3 0 11 14" stroke="#fff" stroke-width="2.8"/>
      </g>
    </g>
  </svg>
</template>

<style scoped>
.listing-scene { color:#709bd4; mask-image:linear-gradient(90deg,transparent,#000 23%); pointer-events:none }
.sun { fill:#ffdd82 }
.cloud { fill:#fff }
.skyline { fill:#b8d6fa }
html.adm-dark .listing-scene { color:#8eb1e2 }
html.adm-dark .cloud { fill:#557395 }
html.adm-dark .sun { fill:#fff0bd }
html.adm-dark .skyline { fill:#375882 }
</style>
