<template>
  <svg class="venue-scene" viewBox="0 0 410 178" aria-hidden="true" focusable="false" fill="none">
    <!-- A neighbourhood pitch seen from the stands. -->
    <circle cx="335" cy="52" r="28" class="sun"/>
    <g class="cloud">
      <path d="M91 54a12 12 0 0 1 11-8 19 19 0 0 1 35-2 12 12 0 0 1 13 10z"/>
      <path d="M290 64a9 9 0 0 1 10-8 15 15 0 0 1 28 0 8 8 0 0 1 9 8z"/>
    </g>
    <g stroke="currentColor" stroke-linecap="round" stroke-width="1.8">
      <path d="M151 29q5 0 7 4 2-4 7-4M170 22q3 0 5 3 2-3 5-3M71 74q4 0 6 3 1-3 5-3"/>
    </g>
    <path class="skyline" d="M26 137v-20h15V97h17v15h8V86h20v13h15V72h5v-5h8v5h5v28h22V78h35v14h104V79h9v8h15v-9h11V67h14v21h17V50h6v-8h7v8h6v37h8V65h21v21h16v64z"/>
    <path fill="#78bcac" d="M17 137 96 102l248 6 66-18v88H0z"/>
    <path fill="#9ec1f3" d="M5 178 157 91l253 22v65z"/>
    <path fill="#cfdfef" d="m55 178 108-76 247 13v63z"/>
    <!-- Three floodlight towers -->
    <g v-for="(pos,i) in [[125,62],[313,40],[386,49]]" :key="i" :transform="'translate('+pos+')'">
      <path d="M0 0v58" stroke="#3765a1" stroke-width="2.8"/>
      <rect x="-11" y="-5" width="22" height="11" rx="2" fill="#31568f"/>
      <path d="M-8-2H8M-8 2H8" stroke="#fff" stroke-dasharray="3 1.4" stroke-width="2.4"/>
    </g>
    <!-- Covered grandstand -->
    <path fill="#254779" d="m120 109 21-23 179-16 90 22v38z"/>
    <path fill="#4684ec" d="M110 104 292 84l118 23v9L109 111z"/>
    <path fill="#2861b8" d="m110 104 182-12 118 21v11H106z"/>
    <path stroke="#e7f4ff" stroke-width="2" d="m107 107 185-9 118 20M153 86l-7 19m56-26-5 23m50-28v25m45-32v32m45-20v27m43-11v18"/>
    <path fill="#769fea" d="M112 91 291 62l119 24-26 13-92-24-192 23z"/>
    <path fill="#f6fcff" d="m100 98 184-29 100 26 26-9v5l-26 10-100-26-184 27z"/>
    <path fill="#234878" d="m100 102 184-27 100 26 26-10v4l-26 10-100-25-184 25z"/>
    <!-- Pitch and goals -->
    <path fill="#179688" d="m71 178 100-68 116-7 123 22v53z"/>
    <path fill="#32b791" d="m104 178 85-69 24-2-65 71zm79 0 48-72 26-1-26 73zm86 0 6-74 19 1 22 73zm85 0-45-70 30 5 71 65z"/>
    <g stroke="#ebfff8" stroke-width="1.5" stroke-linejoin="round">
      <path d="m93 178 87-64 107-6 123 23M143 141l222-15M223 110l-10 10 57-3-4-8"/>
      <ellipse cx="244" cy="134" rx="31" ry="9" transform="rotate(-4 244 134)"/>
      <path d="m232 114 1-12 25-2v12m-25-10 4-4 24-2 3 14m-6-10 3-4"/>
    </g>
    <!-- Running track and foreground planting -->
    <path fill="#437be4" d="M0 169q12-24 65-40l94-19-26 16-55 16q-32 9-34 36H0z"/>
    <path stroke="#d3e5ff" stroke-width="2" d="M28 178q6-28 48-41l62-17M11 178q7-27 55-44l83-20"/>
    <g v-for="(tree,i) in [[42,142,.76],[76,139,1.1],[102,131,.76],[367,166,1.2],[400,154,1.6]]" :key="i" :transform="'translate('+tree[0]+' '+tree[1]+') scale('+tree[2]+')'">
      <path d="M0-24V1" stroke="#145177" stroke-width="3"/>
      <path fill="#17837a" d="M0-7c-17 0-14-33 0-36C11-43 21-7 0-7Z"/>
      <path fill="#3cc599" d="M0-7c-17 0-14-33 0-36 4 10 1 29 0 36Z"/>
    </g>
    <path fill="#116b70" d="M305 178q6-19 25-14 9-19 26-4 19-17 34-4 1-12 20-18v40z"/>
    <path fill="#33b48c" d="M12 178q3-12 18-12 10-19 25-5 19-19 31 0 19-9 28 17zm339 0q5-13 18-9 10-17 25-9 6-7 16-7v25z"/>
    <ellipse cx="244" cy="134" rx="14" ry="4" fill="#093968" opacity=".36"/>
    <path fill="#1c53de" stroke="#fff" stroke-width="3.5" d="M244 126c-4-5-39-45-39-70a39 39 0 1 1 78 0c0 25-35 65-39 70Z"/>
    <path fill="#3975ff" d="M244 19a37 37 0 0 0-37 37c0 15 13 36 24 52 19-21 37-57 37-80a37 37 0 0 0-24-9Z"/>
    <circle cx="244" cy="56" r="16" fill="white"/>
  </svg>
</template>

<style scoped>
.venue-scene { color:#709bd4; mask-image:linear-gradient(90deg,transparent,#000 23%); pointer-events:none }
.sun { fill:#ffdd82 }
.cloud { fill:#fff }
.skyline { fill:#b8d6fa }
html.adm-dark .venue-scene { color:#8eb1e2 }
html.adm-dark .cloud { fill:#557395 }
html.adm-dark .sun { fill:#fff0bd }
html.adm-dark .skyline { fill:#375882 }
</style>
