<script setup>
import { ArrowLeft, ArrowRight, Check, CheckCircle2, Loader2, RefreshCw } from '@lucide/vue'
import { rentalBookingCopy } from '~/utils/rental-booking-copy'

definePageMeta({ key: route => route.fullPath })
const route = useRoute()
const api = useGovistaApi()
const { locale, localePath } = useLocale()
const { customer, restore, request } = useCustomer()
const copy = computed(() => rentalBookingCopy[locale.value])
const { data: options, error } = await useAsyncData(
  `rental-booking-${locale.value}-${route.params.slug}`,
  () => api(`/v1/rental-booking/${route.params.slug}/options`, { query: { locale: locale.value }, timeout: 20000 }),
)
useContentError(error)
const item = computed(() => options.value?.service || {})
const isTransfer = computed(() => item.value.type === 'transfer')
const section = computed(() => isTransfer.value ? 'transfers' : 'cars')
const detailPath = computed(() => localePath(`/${section.value}/${item.value.slug}`))
useSeoMeta({ title: () => `${copy.value.title} · ${item.value.title || ''} | GoVista`, robots: 'noindex, follow' })

const dateKey = date => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
const plusDays = (key, count) => { const date = new Date(`${key}T12:00:00`); date.setDate(date.getDate() + count); return dateKey(date) }
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Yerevan', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
const pickup = /^\d{4}-\d{2}-\d{2}$/.test(String(route.query.date || '')) && String(route.query.date) >= today ? String(route.query.date) : plusDays(today, 1)
const selection = reactive({
  pickup_date: pickup, pickup_time: '10:00', return_date: plusDays(pickup, 1), return_time: '10:00',
  pickup_location: options.value?.locations[0]?.id || null, dropoff_location: options.value?.locations[0]?.id || null,
  round_trip: false, reverse: false, passengers: Math.max(1, Math.min(7, Number(route.query.guests) || 2)), bags: 0,
  class_key: String(route.query.class || options.value?.classes?.[0]?.key || ''), additionals: [],
})
const details = reactive({ first_name: '', last_name: '', email: '', phone: '', flight_number: '', pickup_address: '', dropoff_address: '', message: '', terms_accepted: false })
const step = ref(0)
const loading = ref(false)
const submitting = ref(false)
const quote = ref(null)
const quoteSignature = ref('')
const failure = ref('')
const reference = ref('')
const now = ref(Date.now())
let clock
let version = 0
const submissionKey = ref('')
const formElement = ref(null)
const stepHeading = ref(null)
const receivedPanel = ref(null)
onMounted(async () => {
  submissionKey.value = crypto.randomUUID()
  clock = setInterval(() => { now.value = Date.now() }, 15000)
  await restore()
  if (customer.value) {
    const parts = customer.value.name.split(' ')
    details.first_name ||= parts.shift() || ''
    details.last_name ||= parts.join(' ')
    details.email = customer.value.email
  }
})
onBeforeUnmount(() => { ++version; clearInterval(clock) })
const hasReturn = computed(() => !isTransfer.value || selection.round_trip)
const capacity = computed(() => isTransfer.value ? Math.max(...(options.value?.classes || []).map(c => Number(c.passengers)), 1) : Number(item.value.rental_terms?.passengers || 1))
const luggage = computed(() => isTransfer.value ? Math.max(...(options.value?.classes || []).map(c => Number(c.luggage)), 0) : Number(item.value.rental_terms?.luggage || 0))
const currentSignature = () => JSON.stringify(selection)
const quoteValid = computed(() => quote.value && quoteSignature.value === currentSignature() && Date.parse(quote.value.expires_at) > now.value)
const from = computed(() => selection.reverse ? options.value.destination : options.value.origin)
const to = computed(() => selection.reverse ? options.value.origin : options.value.destination)
const money = value => `${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 2 }).format(Number(value || 0))} AMD`
const selectedAddon = id => selection.additionals.find(option => option.id === id)
const hasDriver = computed(() => Boolean(selectedAddon(10)))
const addonDisabled = option => option.required || (hasDriver.value && [4, 6, 7].includes(option.id))
const selectedClass = computed(() => options.value?.classes?.find(c => c.key === selection.class_key))
watch(() => [selection.passengers, selection.bags], () => {
  if (!isTransfer.value) return
  if (!selectedClass.value || selectedClass.value.passengers < selection.passengers || selectedClass.value.luggage < selection.bags) {
    const eligible = options.value.classes.find(c => c.passengers >= selection.passengers && c.luggage >= selection.bags)
    if (eligible) selection.class_key = eligible.key
  }
}, { immediate: true })
watch(() => selection.pickup_date, value => { if (value && selection.return_date < value) selection.return_date = plusDays(value, 1) })

function toggleAddon(option, enabled) {
  selection.additionals = selection.additionals.filter(value => value.id !== option.id)
  if (enabled) selection.additionals.push({ id: option.id, quantity: 1 })
  if (enabled && option.id === 10) selection.additionals = selection.additionals.filter(value => ![4, 6, 7].includes(value.id))
}
function normalizeAddons() {
  selection.additionals = selection.additionals.filter(value => options.value.additionals.some(option => option.id === value.id))
  for (const option of options.value.additionals) {
    if (option.required && !selectedAddon(option.id)) selection.additionals.push({ id: option.id, quantity: 1 })
  }
  if (hasDriver.value) selection.additionals = selection.additionals.filter(value => ![4, 6, 7].includes(value.id))
}
function validTrip() {
  if (!Number.isInteger(selection.passengers) || selection.passengers < 1 || selection.passengers > capacity.value || !Number.isInteger(selection.bags) || selection.bags < 0 || selection.bags > luggage.value) return false
  const start = Date.parse(`${selection.pickup_date}T${selection.pickup_time}:00+04:00`)
  if (!Number.isFinite(start) || start <= Date.now()) return false
  const end = Date.parse(`${selection.return_date}T${selection.return_time}:00+04:00`)
  if (hasReturn.value && (!Number.isFinite(end) || end <= start)) return false
  if (!isTransfer.value && (!selection.pickup_location || !selection.dropoff_location)) return false
  return true
}
async function calculate(reload = false) {
  failure.value = ''
  if (!validTrip()) { failure.value = copy.value.tripError; return false }
  const current = ++version
  const signature = currentSignature()
  loading.value = true
  try {
    if (reload && !isTransfer.value) {
      const fresh = await api(`/v1/rental-booking/${item.value.slug}/options`, { query: { locale: locale.value, pickup_location: selection.pickup_location, dropoff_location: selection.dropoff_location }, timeout: 20000 })
      if (current !== version || currentSignature() !== signature) return false
      options.value = fresh
      normalizeAddons()
    }
    const sentSignature = currentSignature()
    const result = await api(`/v1/rental-booking/${item.value.slug}/quote`, { method: 'POST', timeout: 35000, body: { ...selection, locale: locale.value } })
    if (current !== version || sentSignature !== currentSignature()) return false
    Object.assign(selection, result.selection)
    quote.value = result
    quoteSignature.value = currentSignature()
    now.value = Date.now()
    return true
  } catch {
    if (current === version) failure.value = copy.value.quoteError
    return false
  } finally { if (current === version) loading.value = false }
}
async function next() {
  if (loading.value || submitting.value) return
  if (!formElement.value.reportValidity()) return
  if ((!quoteValid.value || step.value === 0) && !await calculate(step.value === 0)) return
  step.value = Math.min(2, step.value + 1)
  await focusStep()
}
async function focusStep() {
  await nextTick()
  stepHeading.value?.focus({ preventScroll: true })
  scrollToPanel(formElement.value)
}
function scrollToPanel(element) {
  if (element) window.scrollTo({ top: Math.max(0, window.scrollY + element.getBoundingClientRect().top - 120), behavior: 'instant' })
}
async function previous() {
  step.value--
  failure.value = ''
  await focusStep()
}
function changeChoice(event) {
  const slug = event.target.value
  if (slug !== item.value.slug) navigateTo({ path: localePath(`/booking/${slug}`), query: { date: selection.pickup_date, guests: selection.passengers } })
}
async function submit() {
  if (submitting.value || loading.value) return
  if (!quoteValid.value) { failure.value = copy.value.changed; return }
  if (!formElement.value.reportValidity()) return
  submitting.value = true
  failure.value = ''
  try {
    const { message, email, phone, ...contactDetails } = details
    const result = await request('/v1/bookings', { method: 'POST', body: {
      type: item.value.type, item_id: item.value.id, item_title: item.value.title,
      name: `${details.first_name.trim()} ${details.last_name.trim()}`, email, phone, message,
      start_date: selection.pickup_date, end_date: hasReturn.value ? selection.return_date : null,
      participants: selection.passengers, locale: locale.value, submission_key: submissionKey.value,
      request_details: { ...contactDetails, rental_quote_token: quote.value.token },
    } })
    reference.value = result.reference
    await nextTick()
    receivedPanel.value?.focus({ preventScroll: true })
    scrollToPanel(receivedPanel.value)
  } catch (error) {
    failure.value = error.data?.errors?.['request_details.rental_quote_token'] ? copy.value.changed : copy.value.submitError
  } finally { submitting.value = false }
}
</script>

<template>
  <div class="rental-booking-page">
    <section class="rental-booking-heading container">
      <NuxtLink :to="detailPath" class="rental-booking-back"><ArrowLeft :size="17" />{{ copy.back }}</NuxtLink>
      <p class="section-eyebrow">GoVista</p>
      <h1>{{ copy.title }}</h1>
      <p>{{ item.title }}</p>
    </section>
    <section v-if="reference" ref="receivedPanel" tabindex="-1" class="container rental-booking-received" role="status" aria-live="polite">
      <CheckCircle2 :size="48" /><h2>{{ copy.success }}</h2><p>{{ copy.reference }}: <strong>{{ reference }}</strong></p>
      <p>{{ copy.requestNote }}</p><NuxtLink class="primary-cta" :to="detailPath">{{ copy.another }}</NuxtLink>
    </section>
    <section v-else class="container rental-booking-content">
      <ol class="rental-booking-steps" :aria-label="copy.title">
        <li v-for="(label, index) in [copy.trip, copy.services, copy.details]" :key="label" :class="{ active: step === index, complete: step > index }" :aria-current="step === index ? 'step' : undefined">
          <span><Check v-if="step > index" :size="15" /><template v-else>{{ index + 1 }}</template></span>{{ label }}
        </li>
      </ol>
      <div class="rental-booking-grid">
        <form ref="formElement" class="rental-booking-form" @submit.prevent="submit">
          <fieldset :disabled="loading || submitting">
            <div v-if="step === 0" class="rental-booking-step">
              <h2 ref="stepHeading" tabindex="-1">{{ copy.trip }}</h2>
              <p class="rental-booking-muted">{{ copy.timezone }}</p>
              <label class="rental-booking-field"><span>{{ isTransfer ? copy.route : copy.car }}</span><select :value="item.slug" @change="changeChoice"><option v-for="choice in options.choices" :key="choice.slug" :value="choice.slug">{{ choice.title }}</option></select></label>
              <div v-if="isTransfer" class="rental-booking-route"><strong>{{ from }} → {{ to }}</strong><button type="button" @click="selection.reverse = !selection.reverse"><RefreshCw :size="15" />{{ copy.reverse }}</button></div>
              <div v-if="!isTransfer" class="rental-booking-fields">
                <label class="rental-booking-field"><span>{{ copy.pickup }} · {{ copy.location }}</span><select v-model.number="selection.pickup_location"><option v-for="location in options.locations" :key="location.id" :value="location.id">{{ location.label }}</option></select></label>
                <label class="rental-booking-field"><span>{{ copy.dropoff }} · {{ copy.location }}</span><select v-model.number="selection.dropoff_location"><option v-for="location in options.locations" :key="location.id" :value="location.id">{{ location.label }}</option></select></label>
              </div>
              <div class="rental-booking-fields">
                <label class="rental-booking-field"><span>{{ isTransfer ? copy.pickupDate : copy.pickup }}</span><DatePicker v-model="selection.pickup_date" :min="today" :label="copy.pickupDate" /></label>
                <label class="rental-booking-field"><span>{{ copy.pickupTime }}</span><input v-model="selection.pickup_time" type="time" step="60" required></label>
              </div>
              <label v-if="isTransfer" class="rental-booking-check"><input v-model="selection.round_trip" type="checkbox">{{ copy.roundTrip }}</label>
              <div v-if="hasReturn" class="rental-booking-fields">
                <label class="rental-booking-field"><span>{{ copy.returnDate }}</span><DatePicker v-model="selection.return_date" :min="selection.pickup_date" :label="copy.returnDate" /></label>
                <label class="rental-booking-field"><span>{{ copy.returnTime }}</span><input v-model="selection.return_time" type="time" step="60" required></label>
              </div>
              <div class="rental-booking-fields">
                <label class="rental-booking-field"><span>{{ copy.passengers }}</span><input v-model.number="selection.passengers" type="number" min="1" :max="capacity" required></label>
                <label class="rental-booking-field"><span>{{ copy.bags }}</span><input v-model.number="selection.bags" type="number" min="0" :max="luggage" required></label>
              </div>
            </div>
            <div v-else-if="step === 1" class="rental-booking-step">
              <h2 ref="stepHeading" tabindex="-1">{{ isTransfer ? copy.class : copy.addons }}</h2>
              <div v-if="isTransfer" class="rental-booking-classes">
                <button v-for="option in options.classes" :key="option.key" type="button" :aria-pressed="selection.class_key === option.key" :class="{ selected: selection.class_key === option.key }" :disabled="selection.passengers > option.passengers || selection.bags > option.luggage" @click="selection.class_key = option.key">
                  <strong>{{ option.label[locale] }}</strong><span>{{ copy.capacity }} {{ option.passengers }} {{ copy.passengers.toLowerCase() }} · {{ option.luggage }} {{ copy.bags.toLowerCase() }}</span><b>{{ money(option.price * (selection.round_trip ? 2 : 1)) }}</b>
                </button>
              </div>
              <template v-else>
                <p class="rental-booking-muted">{{ copy.addonsNote }}</p>
                <div v-for="option in options.additionals" :key="option.id" class="rental-booking-addon" :class="{ selected: selectedAddon(option.id) }">
                  <label class="rental-booking-addon-label"><input type="checkbox" :checked="Boolean(selectedAddon(option.id))" :disabled="addonDisabled(option)" @change="toggleAddon(option, $event.target.checked)"><strong>{{ option.title }}</strong><b>{{ money(option.price) }}<small>{{ option.id === 5 ? copy.once : option.id === 11 ? copy.perDay : copy.cappedDaily }}</small></b></label>
                  <p v-if="option.required" class="rental-booking-muted">{{ copy.required }}</p>
                  <details v-if="option.description"><summary>{{ copy.info }}</summary><p>{{ option.description }}</p></details>
                  <label v-if="selectedAddon(option.id) && option.maximum > 1" class="rental-booking-addon-quantity">{{ copy.quantity }}<input v-model.number="selectedAddon(option.id).quantity" type="number" min="1" :max="option.maximum"></label>
                </div>
              </template>
            </div>
            <div v-else class="rental-booking-step">
              <h2 ref="stepHeading" tabindex="-1">{{ copy.details }}</h2>
              <div class="rental-booking-fields">
                <label class="rental-booking-field"><span>{{ copy.firstName }} *</span><input v-model.trim="details.first_name" name="first_name" autocomplete="given-name" maxlength="59" required></label>
                <label class="rental-booking-field"><span>{{ copy.lastName }} *</span><input v-model.trim="details.last_name" name="last_name" autocomplete="family-name" maxlength="60" required></label>
                <label class="rental-booking-field"><span>{{ copy.email }} *</span><input v-model.trim="details.email" name="email" type="email" autocomplete="email" maxlength="190" :readonly="Boolean(customer)" required></label>
                <label class="rental-booking-field"><span>{{ copy.phone }} *</span><input v-model.trim="details.phone" name="phone" type="tel" autocomplete="tel" maxlength="40" required></label>
              </div>
              <label class="rental-booking-field"><span>{{ copy.flight }}</span><input v-model.trim="details.flight_number" name="flight_number" maxlength="40" placeholder="FZ715"></label>
              <label v-if="quote?.pickup_address_required" class="rental-booking-field"><span>{{ copy.pickupAddress }} *</span><input v-model.trim="details.pickup_address" name="pickup_address" autocomplete="off" maxlength="500" required></label>
              <label v-if="quote?.dropoff_address_required" class="rental-booking-field"><span>{{ copy.dropoffAddress }} *</span><input v-model.trim="details.dropoff_address" name="dropoff_address" autocomplete="off" maxlength="500" required></label>
              <label class="rental-booking-field"><span>{{ copy.note }}</span><textarea v-model.trim="details.message" name="message" rows="4" maxlength="3000" /></label>
              <label class="rental-booking-check"><input v-model="details.terms_accepted" name="terms" type="checkbox" required><span>{{ copy.terms }} <NuxtLink :to="localePath('/terms')" target="_blank">{{ copy.termsLink }}</NuxtLink></span></label>
            </div>
          </fieldset>
          <p v-if="failure" class="rental-booking-error" role="alert">{{ failure }}</p>
          <p v-if="quote && !quoteValid && !loading" class="rental-booking-muted" role="status">{{ copy.changed }}</p>
          <div class="rental-booking-actions">
            <button v-if="step > 0" type="button" class="rental-booking-secondary" :disabled="loading || submitting" @click="previous"><ArrowLeft :size="17" />{{ copy.back }}</button>
            <button v-if="step < 2" type="button" class="primary-cta" :disabled="loading || submitting" @click="next"><Loader2 v-if="loading" class="spin" :size="17" />{{ loading ? copy.loading : copy.next }}<ArrowRight v-if="!loading" :size="17" /></button>
            <button v-else type="submit" class="primary-cta" :disabled="loading || submitting || !quoteValid"><Loader2 v-if="submitting" class="spin" :size="17" />{{ submitting ? copy.sending : copy.send }}</button>
          </div>
        </form>
        <aside class="rental-booking-summary">
          <img :src="item.image" :alt="item.title" width="720" height="480">
          <div>
            <h2>{{ copy.summary }}</h2><h3>{{ item.title }}</h3>
            <p v-if="isTransfer">{{ copy.fullFare }}</p>
            <p v-if="quote">{{ quote.origin }} → {{ quote.destination }}</p>
            <p>{{ selection.pickup_date }} · {{ selection.pickup_time }}<template v-if="hasReturn"> → {{ selection.return_date }} · {{ selection.return_time }}</template></p>
            <p>{{ selection.passengers }} {{ copy.passengers.toLowerCase() }} · {{ selection.bags }} {{ copy.bags.toLowerCase() }}</p>
            <dl v-if="quote" :class="{ 'rental-booking-stale': !quoteValid }">
              <template v-if="quote.daily_rate"><dt>{{ copy.daily }}</dt><dd>{{ money(quote.daily_rate) }}</dd><dt>{{ copy.days }}</dt><dd>{{ quote.days }}</dd><dt>{{ copy.rental }}</dt><dd>{{ money(quote.rental_total) }}</dd></template>
              <template v-if="quote.class_label"><dt>{{ copy.class }}</dt><dd>{{ quote.class_label }}</dd></template>
              <template v-if="quote.location_fee"><dt>{{ copy.fees }}</dt><dd>{{ money(quote.location_fee) }}</dd></template>
              <template v-for="addon in quote.additionals" :key="addon.id"><dt>{{ addon.title }} × {{ addon.quantity }}</dt><dd>{{ money(addon.total) }}</dd></template>
              <dt class="rental-booking-total">{{ copy.total }}</dt><dd class="rental-booking-total">{{ money(quote.total) }}</dd>
              <template v-if="quote.deposit"><dt>{{ copy.deposit }}</dt><dd>{{ money(quote.deposit) }}</dd></template>
            </dl>
            <button v-if="!quoteValid && validTrip()" type="button" class="rental-booking-secondary" :disabled="loading || submitting" @click="calculate(step === 0)"><RefreshCw :size="16" />{{ loading ? copy.loading : copy.refresh }}</button>
            <p class="rental-booking-muted">{{ copy.requestNote }}</p>
          </div>
        </aside>
      </div>
    </section>
  </div>
</template>

<style scoped>
.rental-booking-page { background: #f6f7f3; padding-bottom: 72px; }
.rental-booking-heading { padding-block: 32px; }
.rental-booking-heading h1 { font-size: clamp(30px, 4vw, 46px); line-height: 1.3; margin-bottom: 8px; }
.rental-booking-heading > p:last-child { color: var(--muted); }
.rental-booking-back { display: inline-flex; align-items: center; gap: 8px; margin-bottom: 24px; font-weight: 700; font-size: 13px; }
.rental-booking-heading .section-eyebrow { margin-bottom: 10px; }
.rental-booking-steps { display: flex; padding: 0; list-style: none; gap: 28px; margin: 0 0 26px; }
.rental-booking-steps li { display: flex; align-items: center; gap: 9px; color: var(--muted); font-size: 13px; font-weight: 700; }
.rental-booking-steps li > span { display: grid; place-items: center; width: 30px; height: 30px; border: 1px solid var(--line); border-radius: 50%; background: white; }
.rental-booking-steps .active { color: var(--navy); }
.rental-booking-steps .active > span, .rental-booking-steps .complete > span { background: var(--navy); color: white; border-color: var(--navy); }
.rental-booking-grid { display: grid; grid-template-columns: minmax(0, 1fr) 360px; align-items: start; gap: 28px; }
.rental-booking-form, .rental-booking-summary { min-width: 0; background: white; border: 1px solid var(--line); border-radius: 18px; overflow: hidden; }
.rental-booking-form { padding: 28px; }
.rental-booking-form, .rental-booking-received { scroll-margin-top: 100px; }
.rental-booking-step h2:focus, .rental-booking-received:focus { outline: none; }
.rental-booking-form fieldset { padding: 0; border: 0; min-width: 0; }
.rental-booking-step { display: grid; gap: 20px; }
.rental-booking-step h2 { font-size: 23px; }
.rental-booking-fields { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 16px; }
.rental-booking-field { display: grid; gap: 8px; min-width: 0; }
.rental-booking-field > span, .rental-booking-addon-quantity { font-size: 12px; font-weight: 700; }
.rental-booking-field input, .rental-booking-field select, .rental-booking-field textarea, .rental-booking-addon-quantity input { width: 100%; min-width: 0; min-height: 46px; padding: 11px 12px; border: 1px solid #cbd6d1; border-radius: 9px; color: var(--ink); background: white; font: inherit; font-size: 14px; }
.rental-booking-field textarea { resize: vertical; }
.rental-booking-field :deep(.date-picker), .rental-booking-field :deep(.date-picker-trigger) { width: 100%; }
.rental-booking-route { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; background: #f5f7f3; padding: 14px; border-radius: 10px; }
.rental-booking-route strong { overflow-wrap: anywhere; }
.rental-booking-route button { display: flex; align-items: center; gap: 7px; font-size: 12px; color: var(--navy); cursor: pointer; background: transparent; }
.rental-booking-check { display: flex; gap: 10px; align-items: flex-start; line-height: 1.6; font-size: 13px; }
.rental-booking-check input, .rental-booking-addon input[type=checkbox] { flex: 0 0 auto; width: 18px; height: 18px; margin-top: 2px; accent-color: var(--navy); }
.rental-booking-check a { text-decoration: underline; }
.rental-booking-classes { display: grid; gap: 14px; }
.rental-booking-classes button { display: grid; gap: 7px; text-align: left; padding: 18px; border: 1px solid #cbd6d1; border-radius: 12px; background: white; cursor: pointer; }
.rental-booking-classes button.selected, .rental-booking-addon.selected { border-color: var(--navy); background: #f2f7f3; }
.rental-booking-classes button:disabled { opacity: .45; cursor: not-allowed; }
.rental-booking-classes span { font-size: 12px; color: var(--muted); }
.rental-booking-addon { padding: 17px; border: 1px solid var(--line); border-radius: 12px; }
.rental-booking-addon-label { display: flex; align-items: flex-start; gap: 10px; font-size: 14px; }
.rental-booking-addon-label b { margin-left: auto; white-space: nowrap; font-size: 13px; }
.rental-booking-addon-label small { display: block; margin-top: 5px; font-size: 10px; font-weight: 500; color: var(--muted); white-space: normal; text-align: right; }
.rental-booking-addon details { margin-top: 10px; font-size: 12px; line-height: 1.7; color: var(--muted); }
.rental-booking-addon summary { cursor: pointer; color: var(--navy); }
.rental-booking-addon-quantity { display: flex; align-items: center; gap: 14px; margin-top: 12px; }
.rental-booking-addon-quantity input { width: 80px; }
.rental-booking-actions { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 14px; margin-top: 28px; }
.rental-booking-actions .primary-cta { display: inline-flex; align-items: center; justify-content: center; gap: 10px; margin-left: auto; cursor: pointer; }
.rental-booking-actions button:disabled { opacity: .55; cursor: wait; }
.rental-booking-secondary { display: inline-flex; gap: 8px; align-items: center; color: var(--navy); background: transparent; font-size: 13px; font-weight: 700; cursor: pointer; }
.rental-booking-summary { position: sticky; top: 100px; }
.rental-booking-summary > img { width: 100%; height: 170px; object-fit: cover; }
.rental-booking-summary > div { padding: 22px; }
.rental-booking-summary h2 { font-size: 18px; margin-bottom: 12px; }
.rental-booking-summary h3 { font-size: 15px; line-height: 1.5; margin-bottom: 12px; }
.rental-booking-summary p { font-size: 12px; line-height: 1.8; overflow-wrap: anywhere; margin-block: 10px; }
.rental-booking-summary dl { display: grid; grid-template-columns: minmax(0,1fr) auto; gap: 12px 14px; font-size: 12px; border-top: 1px solid var(--line); margin-block: 18px; padding-top: 18px; }
.rental-booking-summary dd { margin: 0; font-weight: 700; text-align: right; }
.rental-booking-summary dt { overflow-wrap: anywhere; }
.rental-booking-total { border-top: 1px solid var(--line); padding-top: 14px; font-size: 16px; font-weight: 800; }
.rental-booking-stale { opacity: .5; }
.rental-booking-muted { color: var(--muted); font-size: 12px; line-height: 1.8; }
.rental-booking-error { color: #a12a20; border-radius: 9px; padding: 12px; margin-top: 18px; background: #fff0ec; font-size: 13px; }
.rental-booking-received { max-width: 740px; padding: 52px 28px; border: 1px solid var(--line); border-radius: 18px; background: white; text-align: center; }
.rental-booking-received > svg { margin: 0 auto 18px; color: #287359; }
.rental-booking-received p { margin-block: 18px; }
.rental-booking-received .primary-cta { display: inline-flex; align-items: center; }
@media(max-width:1000px) { .rental-booking-grid { grid-template-columns: minmax(0,1fr) 310px; gap: 18px; } }
@media(max-width:760px) { .rental-booking-grid { grid-template-columns: minmax(0,1fr); } .rental-booking-summary { position: static; } .rental-booking-summary > img { height: 140px; } .rental-booking-form { padding: 20px 16px; } .rental-booking-steps { gap: 12px; justify-content: space-between; } .rental-booking-steps li { font-size: 11px; gap: 6px; } .rental-booking-steps li > span { width: 25px; height: 25px; } .rental-booking-heading { padding-block: 24px; } }
@media(max-width:400px) { .rental-booking-fields { gap: 12px; } .rental-booking-addon-label { flex-wrap: wrap; } .rental-booking-addon-label b { margin-left: 28px; } }
</style>
