<script setup>
import { ArrowUpRight, Mail, MapPin, MessageCircle, Phone } from '@lucide/vue'
import { toInternationalPhone } from '~/utils/phone'

const api = useGovistaApi()
const { locale, localePath, t } = useLocale()
const travel = useTravelText()
const { data, error } = await useAsyncData(
  () => `global-content-${locale.value}`,
  () => api('/v1/settings', { query: { locale: locale.value } }),
  { watch: [locale] },
)
useContentError(error)

const copy = computed(() => ({
  hy: {
    heading: 'Կապ GoVista-ի հետ',
    title: 'GoVista-ի կապի տվյալները Երևանում | GoVista',
    description: 'Կապվեք GoVista-ի հետ՝ տեղեկանալու Հայաստանի տուրերի, մեքենաների վարձույթի կամ օդանավակայանի տրանսֆերների գներին և հասանելիությանը։',
  },
  ru: {
    heading: 'Контакты GoVista',
    title: 'Контакты GoVista в Ереване | GoVista',
    description: 'Свяжитесь с GoVista в Ереване, чтобы уточнить стоимость и доступность туров по Армении, аренды авто и трансферов из аэропорта.',
  },
  en: {
    heading: 'Contact GoVista',
    title: 'Contact GoVista in Yerevan, Armenia',
    description: 'Contact GoVista in Yerevan to check prices and availability for Armenia tours, car rentals and airport transfers.',
  },
}[locale.value]))

useSeoMeta({
  title: () => copy.value.title,
  description: () => copy.value.description,
  ogTitle: () => copy.value.title,
  ogDescription: () => copy.value.description,
})
</script>

<template>
  <div>
    <section class="page-hero car-hero">
      <div class="container">
        <p class="section-eyebrow">GoVista</p>
        <h1>{{ copy.heading }}</h1>
        <p>{{ copy.description }}</p>
      </div>
    </section>
    <section class="section">
      <div class="container contact-page-details">
        <address class="contact-page-methods">
          <a v-if="data?.phone" :href="`tel:${toInternationalPhone(data.phone)}`"><Phone :size="19" />{{ data.phone }}</a>
          <a v-if="data?.email" :href="`mailto:${data.email}`"><Mail :size="19" />{{ data.email }}</a>
          <span v-if="data?.address"><MapPin :size="19" />{{ data.address }}</span>
          <a v-if="data?.whatsapp" :href="data.whatsapp"><MessageCircle :size="19" />WhatsApp <ArrowUpRight :size="16" /></a>
        </address>
        <nav :aria-label="travel.allServices" class="contact-page-links">
          <NuxtLink :to="localePath('/domestic-tours')">{{ t('nav.domestic') }} →</NuxtLink>
          <NuxtLink :to="localePath('/cars')">{{ t('nav.cars') }} →</NuxtLink>
          <NuxtLink :to="localePath('/transfers')">{{ travel.services.transfers }} →</NuxtLink>
        </nav>
      </div>
    </section>
  </div>
</template>

<style scoped>
.contact-page-details { display: grid; gap: 28px; }
.contact-page-methods { display: grid; gap: 16px; font-style: normal; }
.contact-page-methods > * { display: flex; align-items: center; gap: 12px; width: fit-content; }
.contact-page-links { display: flex; flex-wrap: wrap; gap: 12px 24px; font-weight: 700; }
.contact-page-methods a, .contact-page-links a { text-decoration: underline; text-underline-offset: 4px; }
</style>
