<script setup>
import { useId } from 'vue'
defineProps({ dark: Boolean, venue: Boolean })
const base = useId()
const paint = key => 'url(#' + base + key + ')'
</script>

<template>
  <!-- The pitch, lights and football form one continuous, crop-safe panorama. -->
  <svg class="scene" viewBox="0 0 620 200" preserveAspectRatio="xMaxYMax meet" fill="none" aria-hidden="true">
    <defs>
      <linearGradient :id="base+'sky'" x2="0.2" y2="1">
        <stop :stop-color="dark ? '#173774' : '#1aa79f'" />
        <stop offset="1" :stop-color="dark ? '#6d75c4' : '#94e6ce'" />
      </linearGradient>
      <linearGradient :id="base+'fade'" gradientUnits="userSpaceOnUse" x1="0" x2="300">
        <stop stop-color="var(--pitch)" />
        <stop offset="0.46" stop-color="var(--pitch)" stop-opacity="0"/>
      </linearGradient>
      <linearGradient :id="base+'beam'" x1="0" x2=".6" y2="1">
        <stop stop-color="#fff9be" stop-opacity=".62"/><stop offset="1" stop-color="#fff" stop-opacity="0"/>
      </linearGradient>
      <radialGradient :id="base+'leather'" cx=".32" cy=".27" r=".72">
        <stop offset=".46" stop-color="#fff"/><stop offset=".8" stop-color="#eaf5ff"/><stop offset="1" stop-color="#9ebedd"/>
      </radialGradient>
      <pattern :id="base+'fans'" width="19" height="10" patternUnits="userSpaceOnUse">
        <path d="M1 2h2m7 4h1m5-3h1" stroke="white" stroke-width="2" opacity=".52"/>
        <path d="M4 8h2" stroke="#efff78" stroke-width="2"/>
      </pattern>
      <g :id="base+'tower'">
        <path d="M-3 0h6l2 94H-5z" fill="#124258"/>
        <path d="M0 0v94" stroke="#83b4c5" stroke-width="2"/>
        <path d="M-20 0L0 20L20 0" stroke="#124258" stroke-width="3"/>
        <rect x="-25" y="-10" width="50" height="23" rx="5" fill="#0b364a"/>
        <g v-for="n in 5" :key="n" :transform="'translate('+ (n*9-27) +' 0)'" fill="#fffdd3">
          <rect x="-3.5" y="-6" width="7" height="6" rx="1.5"/><rect x="-3.5" y="3" width="7" height="6" rx="1.5"/>
        </g>
      </g>
    </defs>
    <path d="M0 0h620v200H0z" :fill="paint('sky')"/>
    <circle cx="530" cy="51" :r="dark ? 19 : 31" :fill="dark?'#f6faff':'#ffe79e'"/>
    <path v-if="!dark" d="M486 65h87q-3-12-18-10q-8-14-21-2q-5-4-11 2q-24-3-37 10ZM146 57h97q-9-12-22-8q-13-26-34-3q-20-4-22 7q-13-1-19 4" fill="#e6fff8" opacity=".7"/>
    <path d="M217 121V94h13v-7h9v21h5V77h9v-6h5v29h6V85l11-9v23h5V83q0-25 10-29q9 4 9 29v14h8V72h15v16h12v31m89 4V92h22V71q16 1 17 21v13h6V78h9v14h7V63l10-8v43h6V79h11v10h6V73h15v25h12V83h8v22h25V65l16 8v27h8v-9h22v39" fill="#165273" opacity=".48"/>
    <path d="M468 108l6-35 3-36 3 36 6 35Z" fill="#265674"/>
    <path d="M5 139Q315 80 635 151L650 200H0" fill="#0e4359"/>
    <path d="M30 123Q342 163 632 91V166H30" fill="#0d3648"/>
    <path d="M100 129Q342 163 632 94V142Q341 193 100 143Z" :fill="paint('fans')"/>
    <path d="M118 130Q342 163 632 91M118 146Q342 175 632 118" stroke="#6999af" stroke-width="3"/>
    <path d="M68 150Q395 183 620 135V200H68Z" fill="#28be88"/>
    <path d="M177 150L620 176V192L111 155ZM448 155L620 149V156L496 160Z" fill="#089973"/>
    <path d="M144 154Q406 182 622 142M222 158L160 203M537 154L615 200M4 187Q356 202 624 167" stroke="#d0ffcf" stroke-width="2.5"/>
    <path d="M190 45h47l135 91H153zm385-15h53l15 81-196 23z" :fill="paint('beam')"/>
    <use :href="'#'+base+'tower'" transform="translate(218 45) rotate(8) scale(.86)"/>
    <use :href="'#'+base+'tower'" transform="translate(596 33) rotate(-11)"/>
    <path d="M0 0h301v200H0Z" :fill="paint('fade')"/>
    <g stroke="#e5fa6b" stroke-linecap="round">
      <path d="M68 170Q165 22 329 70Q524 138 618 16" stroke-width="2.4" stroke-dasharray="6 9"/>
      <path d="M325 40l-6-14m-5 21-18-9m153 62 21 2m-32 12 14 8" stroke-width="4"/>
    </g>
    <path d="M293 167L456 163L416 182L252 189Z" fill="#075844" opacity=".28"/>
    <ellipse cx="378" cy="167" rx="62" ry="7" fill="#004439" opacity=".48"/>
    <g transform="translate(379 91) rotate(-18)">
      <circle r="65" :fill="paint('leather')"/>
      <path d="M-61-21L-32-27L-9-8M0 18L-8 43L-30 56M22 4L44 6L61-12M38-39L17-48L-7-61M44 6L44 36L25 54M17-48L10-20M-32-27L-27-50M-41 24L-24 8M-8 43L11 51" stroke="#7195b5" stroke-width="1.7"/>
      <path d="M-25-12L7-24L26 1L5 26L-22 14Z M-62-20Q-58-37-36-55L-25-52L-31-29L-52-18Z M-54 5L-39 24L-43 41Q-62 24-63 8Z M-9 42L14 49L17 61Q-3 69-30 56Z M44 1L59-9L65 2Q63 20 51 37L41 35Z M12-63Q34-60 48-44L37-37L16-46Z" fill="#112c49"/>
      <path d="M-14-9L4-17L14-4" stroke="#416488" stroke-width="3" stroke-linecap="round"/>
      <path d="M-57-7Q-44-55 3-57" stroke="white" stroke-width="4" opacity=".55" stroke-linecap="round"/>
    </g>
    <g v-if="venue" transform="translate(468 127) rotate(8)">
      <path d="M0-27L28-18V0Q28 20 0 33Q-28 20-28 0V-18Z" fill="#dff658" stroke="#153054" stroke-width="3"/>
      <path d="M-12 1L-3 10L14-8" stroke="#134744" stroke-width="6" stroke-linecap="round" stroke-linejoin="round"/>
    </g>
    <path d="M267 25h14m-7-7v14M443 31h9m-4-5v10M528 117h12m-6-6v12M135 106h8m-4-4v8" stroke="#fff" stroke-width="2.5" stroke-linecap="round"/>
  </svg>
</template>
