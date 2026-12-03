<script setup>
import { computed, ref } from 'vue'
import { ImagePlus, X } from 'lucide-vue-next'
import PhotoOrderEditor from './PhotoOrderEditor.vue'
import { uploadImage } from '../lib/imageUpload.js'

const props = defineProps({ modelValue: {type:Array,required:true}, single: Boolean })
const emit = defineEmits(['update:modelValue','busy'])
const chooser = ref(null), uploading = ref(false), over = ref(false), error = ref('')
const limit = computed(() => props.single ? 1 : 12)
async function upload(files) {
  if (uploading.value || !files?.length) return
  error.value = ''
  const remaining = props.single ? 1 : limit.value - props.modelValue.length
  const list = Array.from(files)
  if (list.length > remaining) { error.value = 'Choose up to '+remaining+' more '+(remaining===1?'photo.':'photos.'); return }
  if (list.some(file => !file.type.startsWith('image/'))) { error.value = 'Choose image files to upload.'; return }
  uploading.value = true
  emit('busy', true)
  const next = props.single ? [] : [...props.modelValue]
  try {
    for (const file of list) {
      const response = await uploadImage(file,'memberships')
      if (!response.url) throw Error(response.error || 'Photo upload failed.')
      next.push(response.url)
      emit('update:modelValue', [...next])
    }
  } catch (e) { error.value = e.message }
  finally { uploading.value = false; emit('busy', false) }
}
function drop(event) { over.value=false; upload(event.dataTransfer.files) }
</script>
<template>
  <div class="mp-gallery">
    <PhotoOrderEditor v-if="!single && modelValue.length" :model-value="modelValue" @update:model-value="emit('update:modelValue',$event)" />
    <div v-if="single && modelValue[0]" class="mp-portrait">
      <img :src="modelValue[0]" alt="Coach portrait" />
      <button type="button" class="btn btn-secondary btn-sm" :disabled="uploading" @click="emit('update:modelValue',[])"><X :size="14"/> Remove photo</button>
    </div>
    <button v-if="single || modelValue.length < limit" type="button" class="mp-drop" :class="{over}" :disabled="uploading" @click="chooser.click()" @dragover.prevent="over=true" @dragleave.prevent="over=false" @drop.prevent="drop">
      <ImagePlus :size="22"/><b>{{uploading?'Uploading…':single && modelValue.length?'Replace coach photo':single?'Add coach photo':'Add listing photos'}}</b>
      <span>{{ single ? 'Choose an image or drop it here' : 'Choose images or drop them here · Up to 12 photos' }}</span>
    </button>
    <input ref="chooser" type="file" hidden accept="image/*" :multiple="!single" @change="upload($event.target.files); $event.target.value=''" />
    <p v-if="error" class="mp-error" role="alert">{{error}}</p>
  </div>
</template>
<style scoped>
.mp-gallery { display:grid; gap:10px; min-width:0; }
.mp-drop { width:100%; display:grid; justify-items:center; gap:5px; min-height:94px; padding:15px; border:1px dashed var(--border); border-radius:8px; color:var(--text); background:var(--bg); cursor:pointer; }
.mp-drop svg { color:var(--primary); }.mp-drop span { font-size:12px; color:var(--text-muted); }.mp-drop:hover,.mp-drop.over { border-color:var(--primary); }
.mp-portrait { display:flex; align-items:center; gap:12px; }.mp-portrait img { width:72px; height:72px; border-radius:50%; object-fit:cover; }
.mp-error { color:var(--danger-ink); font-size:13px; margin:0; }
</style>
