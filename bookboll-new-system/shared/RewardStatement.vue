<script setup>
defineProps({ account: {type:Object,required:true}, currency:String, factor:Number, busy:Boolean, error:String })
defineEmits(['more'])
const states = { released:'Checkout closed', correction:'Points correction', pending:'Awaiting payment', paid:'Paid', adjusted:'Partly refunded', reversed:'Reversed' }
const count = value => Number(value).toLocaleString()
const day = value => new Date(value).toLocaleDateString('en-GB',{day:'numeric',month:'short',year:'numeric'})
</script>

<template>
  <div class="point-statement">
    <div class="ps-metrics">
      <div v-for="[key,label] in [['earned','Earned'],['used','Used'],['held','On hold'],['expired','Expired']]" :key="key">
        <span>{{ label }}</span><b>{{ count(account[key]) }}</b>
      </div>
    </div>
    <p v-if="account.held">Checkout holds are released if the payment expires.</p>
    <p v-if="account.offset">{{ count(account.offset) }} points from a reversed purchase will come out of future earnings.</p>
    <p v-if="account.next_expiry" class="ps-expiry">{{ count(account.next_expiry.points) }} points expire on {{ day(account.next_expiry.date) }}</p>
    <div v-for="entry in account.entries" :key="entry.id" class="ps-row">
      <div>
        <strong>{{ entry.kind === 'adjustment' ? 'Correction' : entry.kind === 'bookings' ? 'Booking' : 'Membership' }} #{{ entry.reference }}</strong>
        <span>{{ day(entry.date) }} · {{ states[entry.state] }}</span>
        <span v-if="entry.discount_minor">Original discount · {{ currency }} {{ (entry.discount_minor/factor).toFixed(Math.log10(factor)) }}</span>
      </div>
      <div class="ps-effects">
        <b v-if="entry.earned" class="ps-gain">+{{ count(entry.earned) }} earned</b>
        <b v-if="entry.used">−{{ count(entry.used) }} used</b>
        <b v-if="entry.held">{{ count(entry.held) }} on hold</b>
        <span v-if="entry.reversed">{{ count(entry.reversed) }} earned points reversed</span>
        <span v-if="entry.released">{{ count(entry.released) }} released from hold</span>
        <span v-if="entry.restored">{{ count(entry.restored) }} restored</span>
        <span v-if="entry.expired">{{ count(entry.expired) }} expired</span>
        <span v-if="!entry.earned && !entry.used && !entry.held && !entry.restored && !entry.reversed && !entry.released">No points</span>
      </div>
    </div>
    <p v-if="error" role="alert">{{ error }}</p>
    <button v-if="account.has_more" type="button" :disabled="busy" @click="$emit('more')">{{ busy ? 'Loading…' : 'Show older activity' }}</button>
  </div>
</template>

<style scoped>
.point-statement { font-size:14px; font-variant-numeric:tabular-nums; line-height:1.5; overflow-wrap:anywhere; }
.ps-metrics { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; background:color-mix(in srgb,currentColor 5%,transparent); border-radius:12px; padding:14px; margin-bottom:12px; }
.ps-metrics b,.ps-row span { display:block; }
.ps-metrics b { font-size:17px; }
.point-statement span,.point-statement p { color:var(--muted,var(--text)); font-size:13px; }
.point-statement p { margin:8px 0; }
.point-statement .ps-expiry { color:inherit; font-weight:600; }
.ps-row { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px; border-top:1px solid var(--border); padding:14px 0; }
.ps-effects { display:grid; text-align:end; margin-inline-start:auto; }
.ps-gain { color:var(--positive-ink,inherit); }
.point-statement button { width:100%; min-height:44px; background:transparent; border:1px solid var(--border); border-radius:10px; color:inherit; cursor:pointer; font-weight:600; }
@media(max-width:500px){ .ps-metrics { grid-template-columns:1fr 1fr; } .ps-row { align-items:start; flex-direction:column; } .ps-effects { margin:0; text-align:start; display:flex; gap:10px; flex-wrap:wrap; } }
</style>
