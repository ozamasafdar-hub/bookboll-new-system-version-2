<script setup>
defineProps({ sport: String, hangout: Boolean })
</script>

<template>
  <svg class="event-art" viewBox="0 0 340 240" fill="none" aria-hidden="true" focusable="false">
    <g v-if="hangout">
      <circle cx="231" cy="144" r="85" fill="#ffbd66" />
      <path d="M0 232Q90 130 227 176T390 115V260H0" fill="#3969ea"/>
      <path d="M25 248Q136 166 240 203T370 155" stroke="#bddaff" stroke-width="3"/>
      <path d="M143 54l6 17 17 6-17 6-6 17-6-17-17-6 17-6zM297 20l4 11 11 4-11 4-4 11-4-11-11-4 11-4z" fill="white"/>
    </g>
    <g v-else>
      <g transform="rotate(-27 230 150)">
        <path fill="#517aff" opacity=".48" d="M87 -100H383V370H87z"/>
        <path stroke="#c6e3ff" stroke-width="2" opacity=".4" d="M87 -100V370M108 -100V370M351 -100V370M87 46H383M87 214H383M230 46V-100M230 214V370"/>
        <path stroke="white" opacity=".5" stroke-width="4" d="M80 130H390"/>
        <circle v-if="!/badminton/i.test(sport)" cx="230" cy="130" r="56" stroke="white" stroke-width="3" opacity=".6" />
      </g>
      <g v-if="/badminton/i.test(sport)">
        <path d="M207 177Q263 175 365 81M223 186Q292 171 349 129" stroke="#a4d5ff" stroke-linecap="round" stroke-width="3"/>
        <path d="M241 192Q284 186 313 169" stroke="#ffd066" stroke-linecap="round" stroke-width="5"/>
        <g transform="translate(207 141) rotate(41)">
          <path d="M-22 2L-57-96Q-58-107-47-110L-31-106Q-26-118-14-115L0-110Q10-121 23-112L30-106Q51-114 57-99L21 2Z" fill="#e6f4ff"/>
          <path d="M-57-96L-31-106L-13-7H-20ZM-31-106L0-110L-5-7H-12ZM30-106L57-99L21-3L12-7Z" fill="white"/>
          <path d="M-31-106L-12-7M0-110V-7M30-106L12-7M-42-57Q0-68 42-57M-37-43Q0-52 37-43" stroke="#8cafea" stroke-width="3"/>
          <path d="M-24-7Q0-15 24-7V6a24 24 0 0 1-48 0Z" fill="#ffc34b"/>
          <path d="M-24-7Q0-15 24-7V3Q0-4-24 3Z" fill="#102863"/>
          <path d="M-14 10q2 8 11 10" stroke="#fff3b6" stroke-width="5" stroke-linecap="round"/>
        </g>
      </g>
      <g v-else>
        <circle cx="190" cy="166" r="25" fill="#ffc754"/>
        <path d="M225 154Q314 134 345 40M235 163Q293 151 330 109" stroke="#c3e3ff" stroke-width="4" stroke-linecap="round"/>
      </g>
    </g>
  </svg>
</template>

<style scoped>
.event-art { position: absolute; right: 0; top: 50%; width: 44%; transform: translateY(-50%); pointer-events: none; mask-image: linear-gradient(90deg, transparent, black 41%); }
@container (max-width: 480px) {
  .event-art { width: 133px; top: -4px; transform: none; mask-image: linear-gradient(90deg, transparent, black 41%), linear-gradient(black 73%, transparent 95%); mask-composite: intersect; }
}
</style>
