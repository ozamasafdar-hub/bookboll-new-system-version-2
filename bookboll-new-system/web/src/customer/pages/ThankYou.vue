<script setup>
import { useRoute, useRouter } from 'vue-router'
import BookingConfirmation from '../../events/checkout/BookingConfirmation.vue'
import { useSeo } from '../../lib/seo.js'

useSeo({ title: 'Booking status', description: 'Check your booking and payment status.', path: '/thank-you' })

const route = useRoute()
const router = useRouter()
</script>

<template>
  <div class="booking-return">
    <BookingConfirmation :booking-ids="route.query.booking_ids" :checkout-session="route.query.checkout_session"
      @book-more="router.push('/venues')" />
  </div>
</template>

<style scoped>
.booking-return { padding-block: 20px 40px; }
</style>
