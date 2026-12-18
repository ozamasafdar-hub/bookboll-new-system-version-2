<script setup>
import { Gift } from 'lucide-vue-next'
defineProps({ sale:Object })
const labels={original:'Original price',promo:'Promotion',discount:'Provider rewards',added_tax:'Tax added',net:'Discounted sale',credit:'Bookboll credit',card:'Card',offline:'Offline',returned:'Refunded'}
</script>
<template>
  <details v-if="sale" class="sale-split">
    <summary><Gift :size="16"/> Sale and payment breakdown</summary>
    <dl>
      <template v-for="(label,key) in labels" :key="key">
        <div v-if="sale[key] || key==='net'" :class="{net:key==='net'}">
          <dt>{{ label }}</dt><dd>{{ ['promo','discount'].includes(key)?'−':'' }}{{ sale.currency }} {{ (sale[key]/sale.factor).toFixed(Math.log10(sale.factor)) }}</dd>
        </div>
      </template>
    </dl>
    <small v-if="sale.discount">Refunds restore eligible points separately. Only the card portion can go back to the card.</small>
  </details>
</template>
<style scoped>
.sale-split{padding:14px;margin:14px 0;border:1px solid var(--border);color:var(--text);border-radius:12px;background:var(--surface);font-size:13px}
summary{cursor:pointer;font-weight:650;color:var(--primary-ink)}
svg{vertical-align:middle;margin-inline-end:5px}
dl div{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:8px 0}
.net{font-weight:700;padding:8px 0;border-block:1px solid var(--border)}
dd{font-variant-numeric:tabular-nums;margin:0}
small{color:var(--muted);line-height:1.5}
</style>
