<script setup>
import { ref, computed } from 'vue'
import BookingScheduleSheet from '../checkout/BookingScheduleSheet.vue'
import LinkComposer from './LinkComposer.vue'
import { arabic } from '../account/labels.js'
import { isEmbedded } from '../../lib/embed.js'
import { isPreviewEnvironment } from '../../lib/brand.js'
const props=defineProps({ bookings:Array, current:Number, manage:Boolean })
defineEmits(['close'])
const anchor=computed(()=>props.current || props.bookings[0].id)
const timesOnly=ref(isEmbedded() || !isPreviewEnvironment(location.hostname))
</script>
<template>
  <BookingScheduleSheet v-if="timesOnly" :arabic="arabic" :bookings="bookings" @close="$emit('close')"/>
  <LinkComposer v-else :anchor="anchor" :current="current" :manage="manage" @schedule="timesOnly=true" @close="$emit('close')"/>
</template>
