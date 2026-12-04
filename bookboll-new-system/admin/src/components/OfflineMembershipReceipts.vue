<script setup>
import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Search, X } from 'lucide-vue-next'
import { apiFetch } from '../lib/api.js'
import { dialogFocus as vDialogFocus } from '../lib/dialogFocus.js'
import TransactionCustomer from './TransactionCustomer.vue'
import MemberReceiptLinks from './MemberReceiptLinks.vue'
const route = useRoute(),
  router = useRouter()
const rows = ref([]),
  page = ref(1),
  last = ref(1),
  search = ref(''),
  busy = ref(false),
  error = ref(''),
  detail = ref(null),
  receipt = ref(null)
const methods = {
  cash: 'Cash',
  card_terminal: 'Card terminal',
  bank_transfer: 'Bank transfer',
  other: 'Other offline method',
}
let version = 0
async function load(number = 1) {
  const seq = ++version
  busy.value = true
  error.value = ''
  const r = await apiFetch('/admin/offline-membership-receipts', {
    query: { page: number, search: search.value },
  })
  if (seq !== version) return
  busy.value = false
  if (!r.success) {
    error.value = r.message
    rows.value = []
    return
  }
  rows.value = r.data.data
  page.value = r.data.current_page
  last.value = r.data.last_page
}
load()
watch(
  () => [route.query.member, route.query.memberReceipt],
  async ([member, id], old, onCleanup) => {
    let active = true
    onCleanup(() => {
      active = false
    })
    detail.value = null
    receipt.value = null
    if (!/^\d+$/.test(String(member || '')) || !/^\d+$/.test(String(id || ''))) return
    const r = await apiFetch('/admin/provider-members/' + member)
    if (!active) return
    const found =
      r.success && r.data.payments.find((p) => String(p.id) === String(id) && p.method !== 'stripe')
    if (!found) {
      error.value = 'This offline receipt is unavailable.'
      return
    }
    detail.value = r.data
    receipt.value = found
  },
  { immediate: true },
)
const money = (n, c) => new Intl.NumberFormat(undefined, { style: 'currency', currency: c }).format(n)
function close() {
  router.replace({ path: '/payments', query: { view: 'offline-memberships' } })
}
</script>
<template>
  <section class="offline-register">
    <div class="or-head">
      <h2>Offline membership receipts</h2>
      <form @submit.prevent="load(1)">
        <input
          v-model.trim="search"
          type="search"
          aria-label="Search offline receipts"
          placeholder="Member name or receipt number"
        /><button class="btn" :disabled="busy"><Search :size="15" />Search</button
        ><button type="button" class="btn" :disabled="busy" @click="load(page)">Refresh</button>
      </form>
    </div>
    <p v-if="error" role="alert">{{ error }}</p>
    <p v-if="busy">Loading receipts…</p>
    <div v-else class="or-table">
      <table>
        <thead>
          <tr>
            <th>Receipt</th>
            <th>Member and listing</th>
            <th>Received</th>
            <th>Method</th>
            <th>Amount</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.id">
            <td>
              <router-link
                :to="{
                  path: '/payments',
                  query: { view: 'offline-memberships', member: r.member_id, memberReceipt: r.id },
                }"
                >Receipt #{{ r.id }}</router-link
              ><small v-if="r.voided_at">Voided</small>
            </td>
            <td>
              {{ r.member_name }}<small>{{ r.program_name }}</small>
            </td>
            <td>{{ r.paid_on }}</td>
            <td>{{ methods[r.method] || r.method }}</td>
            <td>{{ money(r.amount, r.currency) }}</td>
          </tr>
        </tbody>
      </table>
      <p v-if="!rows.length">No matching receipts.</p>
    </div>
    <footer>
      <button class="btn" :disabled="busy || page <= 1" @click="load(page - 1)">Previous</button>Page
      {{ page }} of {{ last
      }}<button class="btn" :disabled="busy || page >= last" @click="load(page + 1)">Next</button>
    </footer>
    <Teleport to="body"
      ><div v-if="receipt" class="or-backdrop" @click.self="close">
        <section
          class="or-detail"
          v-dialog-focus="close"
          role="dialog"
          aria-modal="true"
          aria-labelledby="offline-title"
        >
          <header>
            <div>
              <h2 id="offline-title">Offline receipt #{{ receipt.id }}</h2>
              <small>{{ receipt.paid_on }} · {{ methods[receipt.method] || receipt.method }}</small>
            </div>
            <button class="btn" aria-label="Close receipt" @click="close"><X :size="17" /></button>
          </header>
          <strong class="or-amount">{{ money(receipt.amount, detail.member.currency) }}</strong>
          <p>{{ receipt.voided_at ? 'Voided' : 'Received by the business' }}</p>
          <TransactionCustomer :record="detail.contact" />
          <p v-if="receipt.platform_fee != null">
            System fee {{ money(receipt.platform_fee, detail.member.currency) }}
            <span v-if="receipt.platform_fee_rate != null">({{ Number(receipt.platform_fee_rate) }}%)</span>
          </p>
          <p v-if="receipt.reference">Reference · {{ receipt.reference }}</p>
          <MemberReceiptLinks :member="detail.member" :receipt="receipt" current-payment documents />
        </section></div
    ></Teleport>
  </section>
</template>
<style scoped>
.offline-register,
.or-detail {
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: 10px;
  color: var(--text);
  padding: 20px;
}
.or-head,
.offline-register footer,
.or-detail header,
.or-head form {
  display: flex;
  align-items: center;
  gap: 10px;
  flex-wrap: wrap;
}
.or-head,
.or-detail header {
  justify-content: space-between;
}
.offline-register h2,
.or-detail h2 {
  font-size: 18px;
  margin: 0;
}
.or-table {
  overflow: auto;
  margin: 14px 0;
}
.or-table table {
  width: 100%;
  border-collapse: collapse;
}
.or-table th,
.or-table td {
  padding: 12px 8px;
  border-bottom: 1px solid var(--border);
  text-align: start;
  font-size: 13px;
}
.or-table small,
.or-detail small {
  display: block;
  color: var(--text-muted);
}
.or-table a {
  color: var(--primary);
}
.offline-register footer {
  justify-content: flex-end;
  font-size: 12px;
}
.or-backdrop {
  position: fixed;
  inset: 0;
  z-index: 1200;
  background: #10233366;
  display: flex;
  justify-content: flex-end;
}
.or-detail {
  border-radius: 0;
  width: min(480px, 100%);
  overflow: auto;
}
.or-amount {
  display: block;
  margin-top: 24px;
  font-size: 28px;
}
.or-detail p {
  font-size: 13px;
  margin: 8px 0 16px;
}
</style>
