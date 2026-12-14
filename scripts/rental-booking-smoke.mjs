import assert from 'node:assert/strict'

// Read-only pricing/form checks. Never posts customer details or creates orders.
const origin = (process.argv[2] || 'https://govista.am').replace(/\/$/, '')
const api = `${origin}/api/v1/rental-booking`
const get = async (url, init = {}) => {
  const response = await fetch(url, { ...init, signal: AbortSignal.timeout(40000) })
  assert.equal(response.status, 200, `${url}: ${await response.clone().text()}`)
  return response
}
const quote = async (slug, body) => (await get(`${api}/${slug}/quote`, {
  method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body),
})).json()
const date = days => new Date(Date.now() + days * 86400000).toISOString().slice(0, 10)
const selection = { locale: 'en', pickup_date: date(30), pickup_time: '10:00', return_date: date(35), return_time: '12:00',
  pickup_location: 1, dropoff_location: 2, round_trip: false, reverse: false, passengers: 2, bags: 1, class_key: '',
  additionals: [{ id: 1, quantity: 2 }, { id: 7, quantity: 1 }],
}
let checks = 0
for (const locale of ['hy', 'ru', 'en']) {
  for (const slug of ['car-ford-fiesta', 'transfer-zvartnots-tsaghkadzor']) {
    const response = await get(`${api}/${slug}/options?locale=${locale}`)
    assert.ok(response.headers.get('cache-control')?.includes('no-store'))
    assert.ok(!/swift/i.test(JSON.stringify(await response.json())))
    const page = await get(`${origin}/${locale}/booking/${slug}`)
    const html = await page.text()
    assert.ok(/content="noindex/.test(html), 'Booking forms must be noindex')
    assert.ok(!/swift/i.test(html), 'Supplier name must not appear in public forms')
    checks++
  }
}
const car = await quote('car-ford-fiesta', selection)
const params = new URLSearchParams({ 'slugParams[slug]': 'ford-fiesta', language_id: 'en' })
const fields = { slug: 'ford-fiesta', language_id: 'en', pick_up_date: selection.pickup_date, pick_up_time: selection.pickup_time,
  drop_off_date: selection.return_date, drop_off_time: selection.return_time, pick_up_location: 1, drop_off_location: 2 }
for (const [key, value] of Object.entries(fields)) params.set(`generalParams[${key}]`, String(value))
selection.additionals.forEach((extra, i) => {
  params.set(`generalParams[additionals][${i}][id]`, String(extra.id))
  params.set(`generalParams[additionals][${i}][my_count]`, String(extra.quantity))
})
const source = await (await get(`https://swift.rent/backend/api/booking/step-3?${params}`)).json()
assert.equal(source.success, true)
for (const [publicKey, sourceKey] of [['total', 'totalPrice'], ['daily_rate', 'dayPrice'], ['days', 'daysDifference']]) {
  assert.equal(Number(car[publicKey]), Number(source[sourceKey]), publicKey)
}
const locations = source.locations.flatMap(group => group.locations)
assert.equal(car.location_fee, Number(source.extraFee) + [1, 2].reduce((sum, id) => sum + Number(locations.find(item => item.id === id).price), 0))
assert.equal(car.deposit, Number(source.product.kasko_deposit))
checks++
const options = await (await get(`${api}/transfer-zvartnots-tsaghkadzor/options?locale=en`)).json()
const minivan = options.classes.find(item => item.key === 'minivan')
const transfer = await quote('transfer-zvartnots-tsaghkadzor', { ...selection, reverse: true, round_trip: true,
  passengers: 5, bags: 5, class_key: 'minivan', additionals: [] })
assert.equal(transfer.total, minivan.price * 2)
assert.equal(transfer.origin, options.destination)
assert.equal(transfer.destination, options.origin)
assert.equal(transfer.pickup_address_required, true)
checks++
const sitemap = await (await get(`${origin}/sitemap.xml`)).text()
assert.ok(!sitemap.includes('/booking/'))
assert.equal([...sitemap.matchAll(/<loc>/g)].length, 300)
checks++
console.log(`Rental booking smoke: ${checks} checks passed; car matches source; transfer round trip matches synchronized fare; no orders created.`)
