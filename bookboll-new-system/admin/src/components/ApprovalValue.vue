<script setup>
import {computed} from 'vue'
import {ImageOff, ExternalLink} from 'lucide-vue-next'
import {safeReviewUrl,reviewText,humanLabel} from '../lib/approvalPresentation.js'
const props=defineProps({value:{default:null},field:{type:String,default:''},currency:{type:String,default:''}})
const gallery=computed(()=>['photo_url','photos','images','brand_logo_url'].includes(props.field))
const images=computed(()=>[...(Array.isArray(props.value)?props.value:[props.value])].map(v=>safeReviewUrl(typeof v==='object'?v?.url||v?.src:v)).filter(Boolean))
</script>
<template>
 <div v-if="gallery" class="av-gallery"><template v-if="images.length"><a v-for="(src,i) in images" :key="src" :href="src" target="_blank" rel="noopener noreferrer" :aria-label="`Open ${humanLabel(field).toLowerCase()} ${i+1}`"><img :src="src" :alt="`${humanLabel(field)} ${i+1}`" loading="lazy" referrerpolicy="no-referrer"/></a></template><span v-else class="av-empty"><ImageOff :size="16"/>No image provided</span></div>
 <a v-else-if="field==='maps_url'&&safeReviewUrl(value)" :href="safeReviewUrl(value)" target="_blank" rel="noopener noreferrer" class="av-link">Open map <ExternalLink :size="14"/></a>
 <div v-else-if="Array.isArray(value)" class="av-list"><span v-if="!value.length" class="av-empty">None added</span><template v-for="(entry,i) in value" :key="i"><ApprovalValue v-if="entry&&typeof entry==='object'" :value="entry" :currency="currency"/><span v-else class="av-chip">{{reviewText(entry)}}</span></template></div>
 <dl v-else-if="value&&typeof value==='object'" class="av-object"><template v-for="(entry,key) in value" :key="key"><dt>{{humanLabel(key)}}</dt><dd><ApprovalValue :value="entry" :field="key" :currency="currency"/></dd></template></dl>
 <span v-else :class="{'av-empty':value==null||value===''}">{{reviewText(value,field,currency)}}</span>
</template>
<style scoped>
.av-gallery{display:flex;flex-wrap:wrap;gap:10px}.av-gallery a{display:block;border:1px solid var(--border);border-radius:10px;overflow:hidden;background:var(--bg)}.av-gallery img{width:112px;height:84px;object-fit:cover;display:block;color:var(--text-muted);font-size:12px}.av-empty{color:var(--text-muted);display:inline-flex;align-items:center;gap:7px;font-weight:400}.av-link{display:inline-flex;align-items:center;gap:6px;color:var(--info-ink)}.av-list{display:flex;flex-wrap:wrap;gap:7px}.av-chip{background:var(--bg-subtle);border:1px solid var(--border);border-radius:6px;padding:3px 8px;font-size:12px}.av-object{display:grid;grid-template-columns:minmax(90px,1fr) minmax(0,2fr);gap:8px 12px;margin:0;width:100%}.av-object dt{color:var(--text-muted);font-size:12px}.av-object dd{margin:0;min-width:0}.av-gallery a:focus-visible{outline:2px solid var(--info-ink);outline-offset:3px}
</style>
