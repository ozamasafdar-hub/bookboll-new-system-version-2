<script setup>
defineProps({scene:String})
</script>

<template>
  <!-- The pitch remains fixed while the object changes from invitation to key to ticket. -->
  <svg class="guest-art" viewBox="0 0 276 164" fill="none" aria-hidden="true" focusable="false">
    <circle cx="198" cy="63" r="54" fill="#FFCE61"/>
    <path d="M18 115Q75 46 143 91T276 71V164H18Z" fill="#1e8e89"/>
    <path d="M0 146Q89 58 146 109T276 94V164H0Z" fill="#076961"/>
    <path d="M22 145 186 94 272 132 121 164M102 121l76 33" stroke="#96eacb" stroke-width="2.5"/>
    <ellipse cx="138" cy="137" rx="27" ry="12" stroke="#96eacb" stroke-width="2" transform="rotate(-6 138 137)"/>
    <g stroke="#b0ebef" stroke-width="3"><path d="M46 111V56m-13 0h26M242 113V43m-13 0h26"/></g>
    <g fill="#e0ffff"><rect x="30" y="44" width="33" height="10" rx="3"/><rect x="226" y="31" width="33" height="10" rx="3"/></g>
    <ellipse cx="150" cy="143" rx="71" ry="8" fill="#002f48" opacity=".38"/>
    <g transform="rotate(-9 140 84)">
      <rect x="74" y="41" width="129" height="92" rx="13" fill="#113885"/>
      <rect x="73" y="34" width="129" height="92" rx="13" fill="#f4fcff"/>
      <path d="M84 50h23M84 60h13" stroke="#87b7ed" stroke-width="5" stroke-linecap="round"/>
      <path d="M177 36v88" stroke="#76a3d2" stroke-width="2" stroke-dasharray="4 5"/>
      <path d="M185 55v46m6-46v46" stroke="#2458ab" stroke-width="3"/>
      <g v-if="scene==='key'">
        <circle cx="124" cy="67" r="16" fill="#385fdd"/><path d="M96 109a28 24 0 0 1 56 0Z" fill="#528cff"/>
        <g transform="rotate(-23 175 96)" stroke="#c56c15" stroke-width="14">
          <path d="M165 99h43m-14 0v15m13-15v11"/><circle cx="151" cy="99" r="16"/>
          <g stroke="#ffcb4d" transform="translate(0 -4)"><path d="M165 99h43m-14 0v15m13-15v11"/><circle cx="151" cy="99" r="16"/></g>
        </g>
      </g>
      <g v-else-if="scene==='closed'"><circle cx="131" cy="81" r="29" fill="#fcab49"/><path d="M131 63v19l11 6" stroke="#173556" stroke-width="7" stroke-linecap="round"/></g>
      <g v-else-if="scene==='payment'">
        <rect x="81" y="69" width="91" height="45" rx="7" fill="#255fd7"/>
        <path d="M81 81h91" stroke="#113885" stroke-width="8"/>
        <rect x="90" y="92" width="15" height="11" rx="2" fill="#ffdf7d"/>
        <circle cx="161" cy="74" r="27" fill="#cf730e"/>
        <circle cx="161" cy="70" r="26" fill="#ffce49"/>
        <circle cx="161" cy="70" r="20" stroke="#fff0a6" stroke-width="2"/>
        <path d="m150 70 7 7 15-16" stroke="#94500c" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>
      </g>
      <g v-else>
        <circle cx="132" cy="79" r="30" fill="#008565"/>
        <path d="m117 79 10 10 20-21" stroke="#dcff66" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/>
        <g v-if="scene==='invite'"><path d="M67 67l70 40 71-40v59q0 10-10 10H77q-10 0-10-10Z" fill="#588ffa"/>
        <path d="M68 132l61-39q8-6 16 0l61 39q-3 5-11 5H80q-8 0-12-5" fill="#1e53d0"/></g>
      </g>
    </g>
    <g stroke="#dafa68" stroke-width="4" stroke-linecap="round"><path d="m79 32-7-11m18 7 2-13m-22 26-12-4M222 66l12-5m-16-3 4-11"/></g>
    <circle cx="217" cy="125" r="19" fill="#c9ee3c"/><path d="M199 120q18 0 15 23m5-37q-3 19 16 24" stroke="#fff" stroke-width="3"/>
  </svg>
</template>
