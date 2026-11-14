export const rentalGuides = {
  hy: {
    transport: {
      title: 'Ինչպես ընտրել վարձով մեքենա Երևանում',
      questions: [
        ['Ինչպե՞ս համեմատել օրավարձերը։', 'Բացեք մեքենայի էջը և նայեք ձեր օրերի քանակին համապատասխան սակագինը։ Եթե գնի տակ նշված է «7+ օր», այդ օրավարձն ավելի կարճ վարձակալության համար չի գործում։ Եթե նշված է երաշխիքային ավանդ, հաշվի առեք նաև այն։'],
        ['Ի՞նչ նշել հայտում։', 'Նշեք մեքենան վերցնելու և վերադարձնելու ամսաթվերը, նախընտրելի փոխանցման տուփը և ուղեբեռի քանակը։ Եթե պետք է վերցնել մեքենան օդանավակայանից կամ անցնել Հայաստանի սահմանը, նախ ճշտեք պայմանները GoVista-ի հետ։'],
      ],
    },
    transfer: {
      title: 'Ինչպես պատվիրել տրանսֆեր Զվարթնոցից',
      questions: [
        ['Տրանսֆերի գինը մեկ ուղևորի՞ համար է։', 'Երթուղու էջում գինը նշված է մեկ ուղղությամբ՝ ամբողջ մեքենայի համար։ Համեմատեք Ստանդարտ, ամենագնաց և մինիվեն դասերը՝ ըստ վճարի, նստատեղերի և ուղեբեռի տեղերի։ Առկա դասերը կարող են տարբեր լինել ըստ երթուղու։'],
        ['Ի՞նչ տվյալներ են պետք վարորդին։', 'Հայտում նշեք չվերթի համարը, ժամանման օրը և ժամը, ուղևորների ու ուղեբեռի քանակը և նշանակման հասցեն։ Եթե պետք է մանկական նստատեղ կամ ունեք մեծածավալ ուղեբեռ, նշեք նաև դա։ GoVista-ն կհաստատի գինն ու պայմանները։'],
      ],
    },
  },
  ru: {
    transport: {
      title: 'Как выбрать автомобиль напрокат в Ереване',
      questions: [
        ['Как сравнить цены за сутки?', 'Откройте карточку автомобиля и проверьте тариф для вашего срока. Пометка «7+ дней» означает, что эта цена за сутки не действует при более короткой аренде. Если указан залог, учтите и его.'],
        ['Что указать в заявке?', 'Укажите даты получения и возврата, предпочтительную коробку передач и количество багажа. Если нужна выдача в аэропорту или выезд за пределы Армении, заранее уточните условия у GoVista.'],
      ],
    },
    transfer: {
      title: 'Как заказать трансфер из аэропорта Звартноц',
      questions: [
        ['Цена за пассажира или за машину?', 'На странице маршрута цена указана за машину в одну сторону. Сравните доступные классы по цене, числу пассажиров и объёму багажа. Список классов зависит от маршрута.'],
        ['Какие данные нужны для встречи?', 'Укажите номер рейса, дату и время прибытия, число пассажиров, багаж и адрес назначения. Если нужно детское кресло или есть негабаритный багаж, добавьте это в заявку. GoVista подтвердит цену и условия поездки.'],
      ],
    },
  },
  en: {
    transport: {
      title: 'How to choose a rental car in Yerevan',
      questions: [
        ['How do I compare daily rates?', 'Open the vehicle page and check the rate for your rental length. A daily rate marked “7+ days” applies only to rentals of at least seven days. Check the security deposit where one is listed.'],
        ['What should I include in my inquiry?', 'Send your pickup and return dates, transmission preference and luggage count. Ask GoVista about the terms in advance if you need airport pickup or plan to drive outside Armenia.'],
      ],
    },
    transfer: {
      title: 'How to request a transfer from Zvartnots Airport',
      questions: [
        ['Is the price per passenger or per vehicle?', 'Prices on the route page are one way, per vehicle. Compare the available vehicle classes by price, passenger capacity and luggage space. The classes offered vary by route.'],
        ['What information should I send?', 'Include your flight number, arrival date and time, passenger and luggage counts, and your destination address. Mention a child seat or oversized luggage if needed. GoVista will confirm the fare and trip details.'],
      ],
    },
  },
} as const
