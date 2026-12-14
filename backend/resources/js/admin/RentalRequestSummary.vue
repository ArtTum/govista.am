<script setup>
import { computed } from 'vue';
const props = defineProps({ booking: { type: Object, required: true } });
const snapshot = computed(() => props.booking.request_details?.rental_booking);
const price = computed(() => snapshot.value?.price || {});
const trip = computed(() => snapshot.value?.selection || {});
const money = value => new Intl.NumberFormat('hy-AM', { maximumFractionDigits: 2 }).format(Number(value || 0)) + ' AMD';
</script>

<template>
  <section v-if="snapshot" class="rental-request-summary">
    <h3>Ամրագրման սկզբնական հաշվարկը</h3>
    <dl>
      <dt>Երթուղի / վայրեր</dt><dd>{{ price.origin }} → {{ price.destination }}</dd>
      <dt>Վերցնելը</dt><dd>{{ trip.pickup_date }} · {{ trip.pickup_time }}</dd>
      <template v-if="trip.return_date"><dt>Վերադարձը</dt><dd>{{ trip.return_date }} · {{ trip.return_time }}</dd></template>
      <dt>Ուղևորներ / ուղեբեռ</dt><dd>{{ trip.passengers }} / {{ trip.bags }}</dd>
      <dt>Գնալ–գալ</dt><dd>{{ trip.round_trip ? 'Այո' : 'Ոչ' }}</dd>
      <template v-if="price.class_label"><dt>Մեքենայի դասը</dt><dd>{{ price.class_label }}</dd></template>
      <template v-if="price.daily_rate"><dt>Օրավարձ × օրեր</dt><dd>{{ money(price.daily_rate) }} × {{ price.days }}</dd></template>
      <template v-if="price.location_fee"><dt>Վայրի / ժամի հավելավճար</dt><dd>{{ money(price.location_fee) }}</dd></template>
      <template v-for="option in price.additionals || []" :key="option.id"><dt>{{ option.title }} × {{ option.quantity }}</dt><dd>{{ money(option.total) }}</dd></template>
      <dt>Ընդամենը</dt><dd><strong>{{ money(price.total) }}</strong></dd>
      <template v-if="price.deposit"><dt>Վերադարձվող ավանդ</dt><dd>{{ money(price.deposit) }}</dd></template>
    </dl>
    <p>Սա հայտի ներկայացման պահին հաշվարկված գինն է։ Հասանելիությունն ու վերջնական հաստատումը մշակվում են առանձին։</p>
  </section>
</template>

<style scoped>
.rental-request-summary { padding: 20px; margin-block: 20px; border: 1px solid #dce5df; border-radius: 14px; background: #f5f8f4; }
h3 { margin-bottom: 16px; }
dl { display: grid; grid-template-columns: minmax(150px, .7fr) minmax(0, 1fr); gap: 12px 20px; font-size: 13px; }
dt { color: #627476; }
dd { margin: 0; overflow-wrap: anywhere; }
p { margin-top: 16px; font-size: 12px; color: #627476; line-height: 1.7; }
@media (max-width:600px) { dl { grid-template-columns: minmax(0,1fr); gap: 5px; } dd { margin-bottom: 12px; } }
</style>
