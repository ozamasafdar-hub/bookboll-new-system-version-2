import test from 'node:test'
import assert from 'node:assert/strict'
import {readFileSync} from 'node:fs'

const page = name => readFileSync(new URL('../src/customer/'+name+'.vue',import.meta.url),'utf8')

test('provider accounts lead and old country history stays optional', () => {
  const rewards = page('pages/Rewards')
  assert.match(rewards,/signedIn && countries.length/)
  assert.match(rewards,/previous_countries/)
  assert.match(rewards,/loadCustomerRewards\(id\)/)
  assert.doesNotMatch(rewards,/loyalty-config|rewards-ladder|earning multiplier/)
  assert.doesNotMatch(page('pages/CustomerHome')+page('components/HeroSlideshow'),/loyaltySlide|loadCustomerLoyalty|hs-loy/)
  assert.doesNotMatch(page('pages/CityVenues')+page('pages/Terms'),/marketplace earn rewards points|redemption stays capped/)
  assert.match(page('components/CheckoutRewards'),/quote \|\| \(balance > 0 && retryable\)/)
})
test('refund decisions come before rewards and remain separate from points', () => {
  const wallet = page('pages/CreditWallet')
  assert.ok(wallet.indexOf('<WalletRefundRequests') < wallet.indexOf('class="wallet-rewards"'))
  assert.match(wallet,/to="\/my-wallet\/rewards"/)
  assert.doesNotMatch(page('components/BookingCredit'),/Prefer a bank refund/)
})
