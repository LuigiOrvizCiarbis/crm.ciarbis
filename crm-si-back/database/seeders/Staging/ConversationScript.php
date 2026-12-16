<?php

namespace Database\Seeders\Staging;

/**
 * Arma el guion de una conversación (qué se dice y en qué orden), coherente
 * con la etapa del embudo a la que llegó. No asigna horarios: eso lo hace
 * Timeline. Usa mt_rand, así que el resultado depende de la semilla que fije
 * quien lo llama.
 *
 * Cada turno: [dir in|out, type, content, media key|null, contacts|null, gap]
 * gap: start | reply | same | later | session
 */
final class ConversationScript
{
    /** @var list<array{dir:string,type:string,content:string,media:?string,contacts:?array,gap:string}> */
    private array $turns = [];

    private string $gap = 'start';

    /** @var array<string, string> */
    private array $vars;

    /**
     * @param  array{first:string, full:string, seller:string, product:string, city:string, profile:string, stage:string, qty:int, mes:string}  $ctx
     */
    public function __construct(private readonly array $ctx)
    {
        [$name, $price, , $short] = Catalog::PRODUCTS[$ctx['product']];
        $unit = $ctx['profile'] === 'mayorista' ? (int) round($price * 0.82 / 100) * 100 : $price;
        $this->vars = [
            '{first}' => $ctx['first'],
            '{seller}' => $ctx['seller'],
            '{product}' => $name,
            '{short}' => $short,
            '{price}' => Catalog::price($price),
            '{price_transf}' => Catalog::price(round($price * 0.9 / 100) * 100),
            '{price_neg}' => Catalog::price(round($price * 0.85 / 1000) * 1000),
            '{price_mid}' => Catalog::price(round($price * 0.88 / 1000) * 1000),
            '{seña}' => Catalog::price(round($price * 0.2 / 1000) * 1000),
            '{unit}' => Catalog::price($unit),
            '{total}' => Catalog::price($unit * $ctx['qty']),
            '{qty}' => (string) $ctx['qty'],
            '{city}' => $ctx['city'],
            '{mes}' => $ctx['mes'],
            '{dia}' => Catalog::pick(Catalog::WEEKDAYS),
            '{hora}' => Catalog::pick(['9:30', '10', '11', '12:30', '15', '16:30', '17:30']),
            '{problem}' => Catalog::pick(Catalog::PROBLEMS),
            '{semanas}' => (string) mt_rand(2, 8),
            '{factura}' => '0003-0000'.mt_rand(1000, 9999),
            '{biz}' => Catalog::BUSINESS,
            '{envio}' => Catalog::pick(['A tu zona el envío sale $ 18.000.', 'El envío a tu zona es sin cargo 🙌', 'El envío lo cotizamos según la dirección, ronda los $ 25.000.']),
            '{plazo}' => Catalog::pick(['48 h', '24 a 72 h', 'dos o tres días']),
            '{empresa}' => Catalog::pick(['Construcciones del Sur SRL', 'Hotel Las Lomas', 'Inmobiliaria Rivadavia', 'Consorcio Av. Mitre 2200', 'Gimnasio Fit Zone']),
        ];
    }

    /** @return list<array{dir:string,type:string,content:string,media:?string,contacts:?array,gap:string}> */
    public function build(): array
    {
        match ($this->ctx['profile']) {
            'postventa' => $this->ctx['stage'] === 'soporte' ? $this->support() : $this->sales(),
            'mayorista' => $this->wholesale(),
            default => $this->sales(),
        };

        return $this->turns;
    }

    /** Turnos para dejar la conversación con mensajes entrantes sin leer al final. */
    public function unreadTail(): array
    {
        $this->turns = [];
        $this->gap = Catalog::chance(0.5) ? 'session' : 'later';
        $variant = mt_rand(1, 6);
        match ($variant) {
            1 => $this->in('Hola! ¿Sigue en pie el precio que me pasaste?'),
            2 => $this->in(Catalog::pick(['Hola? 🙂', 'Holaa', 'Buenas!']))->in('¿Me confirmás si llega el sábado?'),
            3 => $this->in('Buenas, ¿pudieron ver lo que les mandé?'),
            4 => $this->in('Te dejo un audio')->audio('in'),
            5 => $this->in('Ahí te mandé el comprobante')->media('in', 'image', 'img_comprobante', ''),
            default => $this->in('Che, una consulta más: ¿el {short} lo tienen en otro color?'),
        };

        return $this->turns;
    }

    // ── Guiones ──────────────────────────────────────────────────────────

    private function sales(): void
    {
        $stage = $this->ctx['stage'];
        $order = ['lead', 'interesado', 'mes', 'reunion1', 'reunion2', 'negociacion', 'cierre', 'reserva', 'ganado'];
        $depth = array_search($stage, $order, true);

        if ($stage === 'partner') {
            $this->partner();

            return;
        }
        if ($stage === 'none') {
            $this->shortChat();

            return;
        }

        $this->opening();
        if ($stage === 'lead') {
            if (Catalog::chance(0.5)) {
                $this->later()->out('{first}, ¿pudiste ver la info? Cualquier duda me escribís 😊');
            }

            return;
        }

        $this->priceAnswer();
        $this->qaRounds(mt_rand(2, 4));
        $this->sprinkle();
        $this->chatter(mt_rand(0, 3));

        if ($stage === 'perdido') {
            if (Catalog::chance(0.5)) {
                $this->negotiation(false);
            }
            $this->lost();

            return;
        }

        if ($stage === 'mes') {
            $this->session()->out('¡Hola {first}! ¿Cómo va? ¿Pudiste pensar lo del {short}?');
            $this->in('Hola {seller}! Este mes no llego, ¿me escribís el mes que viene?');
            $this->out('¡Dale! Te escribo a principio de {mes}. Te dejo el catálogo por las dudas 👇');
            $this->media('out', 'document', 'pdf_catalogo', 'Catálogo de temporada');
            $this->in(Catalog::pick(['Gracias!!', 'Genial, gracias', '👍']));

            return;
        }

        if ($depth === 1) { // interesado
            if (Catalog::chance(0.6)) {
                $this->in(Catalog::pick([
                    'Dale, lo hablo con mi pareja y te aviso',
                    'Buenísimo, lo pienso y te escribo',
                    'Ok, déjame ver y te confirmo',
                    'Genial, mañana te digo',
                ]));
            }
            if (Catalog::chance(0.6)) {
                $this->session()->out(Catalog::pick([
                    '¡Hola {first}! ¿Pudiste pensarlo? Esta semana tenemos envío gratis a {city} 😉',
                    'Hola {first}, te escribo porque mañana se termina la promo de cuotas. ¿Lo vemos?',
                ]));
                if (Catalog::chance(0.6)) {
                    $this->in(Catalog::pick(['Sí sí, el finde lo definimos', 'Gracias por avisar! Lo estoy viendo', 'Todavía no, te aviso']));
                }
            }

            return;
        }

        // reunion1+
        $this->meeting();
        if ($depth >= 4) {
            $this->secondMeeting();
        }
        if ($depth >= 5) {
            $this->negotiation(true);
        }
        if ($depth >= 6) {
            $this->closing();
        }
        if ($depth >= 7) {
            $this->deposit();
        }
        if ($depth >= 8) {
            $this->delivered();
            if (Catalog::chance(0.25)) {
                $this->repurchase();
            }
        }
    }

    private function opening(): void
    {
        $profile = $this->ctx['profile'];
        if ($profile === 'instagram') {
            $this->in(Catalog::pick([
                'Holaa! precio del {short}? 😍',
                'Hola! vi el reel, ¿me pasás info del {short}?',
                'Info por favor 🙏 {short}',
                'Hola! ¿Tenés stock del {short}?',
            ]));
        } elseif ($profile === 'facebook') {
            $this->in(Catalog::pick([
                'Buenas tardes, quisiera saber el precio del {short}. Gracias',
                'Hola, ¿todavía tienen el {product} de la publicación?',
                'Buen día. Precio y formas de pago del {short} por favor',
            ]));
        } else {
            $greet = Catalog::pick(['Hola! buenas tardes', 'Buenas!', 'Hola, cómo va?', 'Buen día, una consulta', 'Hola!! vi la publicación en Instagram']);
            $ask = Catalog::pick([
                '¿Me pasás el precio del {short}?',
                '¿Tenés el {product}? ¿Qué precio tiene?',
                'Quería consultar por el {short}, ¿hay stock?',
                '¿A cuánto está el {short}?',
            ]);
            if (Catalog::chance(0.5)) {
                $this->in($greet)->in($ask);
            } else {
                $this->in($greet.' '.$ask);
            }
        }

        if ($this->ctx['stage'] === 'lead' && Catalog::chance(0.5)) {
            $this->out('¡Hola! Soy {seller} de {biz} 😊 Sí, tenemos stock. ¿Para qué zona sería así te paso precio con envío?');
        }
    }

    private function priceAnswer(): void
    {
        $image = Catalog::PRODUCTS[$this->ctx['product']][2];
        $this->out(Catalog::pick([
            '¡Hola {first}! Soy {seller} de {biz} 😊 Sí, tenemos stock. El {product} está {price}. Pagando por transferencia te queda en {price_transf}.',
            '¡Buenas {first}! ¿Cómo estás? El {short} sale {price}, hasta 6 cuotas sin interés. Por transferencia tenés 10% off ({price_transf}).',
        ]));
        if ($image !== null && Catalog::chance(0.7)) {
            $this->media('out', 'image', $image, Catalog::pick(['Te paso una foto 👇', 'Así es el equipo', '']));
        }
        if (Catalog::chance(0.35)) {
            $this->media('out', 'document', 'pdf_catalogo', 'Te dejo el catálogo con todos los modelos');
        }
    }

    private function qaRounds(int $rounds): void
    {
        if ($rounds <= 0) {
            return;
        }
        $pool = [
            ['¿Hacen envíos a {city}?', 'Sí, hacemos envíos a {city} 🚚 {envio}'],
            ['¿En cuántas cuotas lo puedo pagar?', 'Tenés hasta 6 cuotas sin interés con tarjetas bancarias, o 12 con interés. Por transferencia 10% off 😉'],
            ['¿La instalación está incluida?', 'La instalación va aparte, la hacen nuestros técnicos matriculados. Te la cotizo según el lugar.'],
            ['¿Tiene garantía?', 'Sí, 12 meses de garantía oficial del fabricante + service propio.'],
            ['¿Aceptan Mercado Pago?', 'Sí, aceptamos Mercado Pago, transferencia, débito y crédito.'],
            ['¿Tienen local para ir a verlo?', '¡Sí! Estamos en Av. Hipólito Yrigoyen 1234, Lanús (dirección de demo). De lunes a sábado de 9 a 19.'],
            ['¿Cuánto tarda en llegar?', 'Entre 24 y 72 h hábiles según la zona. A {city} suele ser {plazo}.'],
            ['¿El precio es final o tiene IVA aparte?', 'Es precio final, IVA incluido 👍'],
            ['¿Se puede retirar por el depósito?', 'Sí, podés retirar sin cargo por el depósito de Avellaneda.'],
            ['¿Me lo podés reservar hasta el viernes?', 'Te lo reservo hasta el viernes; el precio te lo sostengo con una seña.'],
            ['¿Consume mucho?', 'Es clase A, consume poco. En el catálogo tenés la ficha técnica 📄'],
            ['¿Lo tenés en otro color?', 'Lo tenemos en blanco y en acero (el acero tiene un recargo de $ 45.000).'],
        ];
        $keys = array_rand($pool, min($rounds, count($pool)));
        foreach ((array) $keys as $key) {
            [$question, $answer] = $pool[$key];
            $this->in($question);
            $this->out($answer);
            if (Catalog::chance(0.55)) {
                $this->in(Catalog::pick(['Genial', 'Buenísimo, gracias', 'Dale', 'Joya 👍', 'Ah perfecto', 'Ok', 'Bárbaro']));
            }
        }
    }

    /** Sesiones de seguimiento: el vendedor reactiva el chat o el cliente vuelve con otra duda. */
    private function chatter(int $sessions): void
    {
        if ($sessions <= 0) {
            return;
        }
        $pool = [
            [['out', '¡Hola {first}! Te cuento que esta semana tenemos 12 cuotas sin interés con Banco Provincia 💳'], ['in', 'Ah mirá, buenísimo'], ['in', '¿Aplica también para el {short}?'], ['out', 'Sí, aplica para todo el catálogo hasta el domingo.']],
            [['in', '{seller}, ¿tienen ventiladores también? Con este calor no se aguanta 🥵'], ['out', 'Sí! El ventilador de pie de 20" está $ 89.900. Si lo sumás con el {short} te lo dejo en $ 79.900.'], ['in', 'Dale, lo tengo en cuenta']],
            [['out', 'Hola {first}, ¿cómo andás? Te escribo porque se viene aumento de lista la semana que viene. Si querés te congelo el precio con una seña.'], ['in', 'Uh, ¿cuánto sería la seña?'], ['out', 'Con el 20% ({seña}) te lo congelo 15 días.'], ['in', 'Ok, lo hablo y te aviso']],
            [['in', 'Buenas! Una pregunta, ¿el {short} entra en un hueco de 60 cm?'], ['out', 'Dejame que me fijo la ficha técnica y te confirmo.'], ['out', 'Sí, mide 59,5 cm de ancho, entra justo 👌'], ['in', 'Genial gracias!!']],
            [['in', 'Hola {seller}, ¿atienden los sábados?'], ['out', 'Sí, los sábados de 9 a 13 h.'], ['in', '👍']],
            [['out', '{first}, ¿te puedo ayudar con algo más? Quedo atento 😊'], ['in', 'Por ahora no, gracias. Cualquier cosa te escribo']],
            [['in', 'Che, ¿me reenviás el precio que me pasaste? No lo encuentro'], ['out', 'Sí, claro: el {product} está {price}, o {price_transf} por transferencia.'], ['in', 'Gracias!']],
        ];
        foreach ((array) array_rand($pool, min($sessions, count($pool))) as $key) {
            $this->session();
            foreach ($pool[$key] as [$dir, $text]) {
                $this->push($dir, 'text', $text);
            }
            if (Catalog::chance(0.15)) {
                $this->media('in', 'sticker', Catalog::pick(['stk_ok', 'stk_feliz']), '');
            }
        }
    }

    /** Audios, contactos compartidos y stickers sueltos. */
    private function sprinkle(): void
    {
        if (Catalog::chance(0.18)) {
            $this->in('Te mando un audio que estoy manejando');
            $this->audio('in');
            $this->out('¡Dale {first}! Escuché el audio. Sí, se puede sin problema 👌');
        }
        if (Catalog::chance(0.07)) {
            $this->in('Te paso el contacto de mi cuñado que también quiere uno');
            $this->contact('in');
            $this->out('¡Gracias {first}! Ya le escribo 🙌');
        }
        if (Catalog::chance(0.05)) {
            $this->audio('out');
        }
    }

    private function meeting(): void
    {
        $this->session();
        if (Catalog::chance(0.5)) {
            $this->in('Hola {seller}! ¿Puedo pasar a verlo por el local?');
            $this->out('¡Claro! Te espero el {dia} a las {hora}. Estamos en Av. Hipólito Yrigoyen 1234, Lanús (dirección de demo).');
        } else {
            $this->out('Hola {first}, ¿te parece si te llamo el {dia} a las {hora} y lo vemos bien?');
            $this->in(Catalog::pick(['Dale, perfecto', 'Sí, a esa hora estoy', 'Mejor un rato más tarde, pero sí']));
        }
        $this->in(Catalog::pick(['Listo, agendado', 'Ahí estaré 👍', 'Perfecto, gracias']));
    }

    private function secondMeeting(): void
    {
        $this->session();
        $this->out('¡Gracias por venir {first}! Como charlamos, te armo el presupuesto con la instalación incluida.');
        $this->media('out', 'document', 'pdf_presupuesto', 'Presupuesto');
        $this->in('Gracias! Lo miro con calma');
        if (Catalog::chance(0.5)) {
            $this->later()->in('¿Podemos ver de nuevo el tema de la instalación el {dia}?');
            $this->out('Sí, ¿te queda bien a las {hora}?');
            $this->in('Dale');
        }
    }

    private function negotiation(bool $agreed): void
    {
        $this->session();
        $this->in(Catalog::pick([
            '{seller}, en otro lado lo vi más barato. ¿Me lo dejás en {price_neg}?',
            '¿Hay algún descuento si pago todo junto? ¿Me lo dejás en {price_neg}?',
        ]));
        $this->out('Mirá {first}, lo máximo que puedo hacer es {price_mid} pagando por transferencia, con el envío incluido.');
        if ($agreed) {
            $this->in(Catalog::pick(['Mmm ok, dejame pensarlo hasta mañana', 'Bueno, lo hablo en casa y te digo', 'Dale, me sirve']));
        }
    }

    private function closing(): void
    {
        $this->session();
        $this->in('Dale, lo quiero. ¿Cómo hago para pagar?');
        $this->out('¡Buenísimo {first}! 🎉 Podés transferir al alias SURHOGAR.DEMO (cuenta ficticia) o pagar con link de Mercado Pago. ¿Me pasás nombre completo y DNI para la factura?');
        $this->in('{first}, DNI 30.123.456 (dato de prueba)');
    }

    private function deposit(): void
    {
        $this->later();
        $this->in('Listo, te transferí la seña de {seña}');
        $this->media('in', 'image', 'img_comprobante', '');
        $this->out('¡Recibido! Gracias {first} 🙌 Te queda reservado. El saldo lo abonás contra entrega.');
        if (Catalog::chance(0.4)) {
            $this->media('in', 'sticker', Catalog::pick(['stk_ok', 'stk_feliz']), '');
        }
    }

    private function delivered(): void
    {
        $this->later();
        $this->in('¿Cuándo me llega?');
        $this->out('Sale mañana en el reparto de {city}, te llega entre las 9 y las 18. El chofer te avisa antes de llegar.');
        $this->session();
        $this->in(Catalog::pick(['Ya llegó, impecable! Gracias {seller}', 'Llegó todo perfecto, mil gracias!!', 'Ya lo tengo instalado, una masa 🔥']));
        if (Catalog::chance(0.5)) {
            $this->media('in', 'image', 'img_cliente', 'Así quedó');
        }
        $this->media('in', 'sticker', Catalog::pick(['stk_feliz', 'stk_amor', 'stk_ok']), '');
        $this->out('¡Qué bueno {first}! Cualquier cosa estamos acá. Si nos dejás una reseña en Google nos ayudás un montón ⭐');
    }

    private function repurchase(): void
    {
        $this->session();
        $this->in('Hola {seller}! Volví 😅 ¿Tenés microondas? Es para mi vieja');
        $this->out('¡Hola {first}! Sí, el microondas de 25 L con grill está $ 239.000. A vos te hago el 10% por ser cliente 😉');
        $this->in('Dale, después te confirmo');
    }

    private function lost(): void
    {
        $this->session();
        if (Catalog::chance(0.5)) {
            $this->out('Hola {first}, ¿cómo va? ¿Pudiste definir lo del {short}?');
        }
        $this->in(Catalog::pick([
            'Gracias, pero al final lo compré en otro lado',
            'Me quedó un poco caro, por ahora lo dejo',
            'Al final no lo vamos a comprar, gracias igual!',
        ]));
        $this->out('¡No hay problema {first}! Cualquier cosa acá estamos 😊');
    }

    private function partner(): void
    {
        $this->in(Catalog::pick([
            'Hola, ¿cómo están? Soy de Logística Rápida SRL, hacemos fletes en AMBA. ¿Con quién puedo hablar por distribución?',
            'Buenas! Somos distribuidores de repuestos de refrigeración. ¿Les puedo pasar nuestra lista?',
            'Hola, soy técnico instalador matriculado, ¿necesitan instaladores para la temporada?',
        ]));
        $this->out('¡Hola! Gracias por escribir. Mandanos la info y la pasamos al área de compras.');
        $this->media('in', 'document', 'pdf_catalogo', 'Nuestra propuesta');
        if (Catalog::chance(0.4)) {
            $this->in('Te dejo el contacto de nuestro comercial');
            $this->contact('in');
        }
        $this->out('Recibido, ¡gracias!');
    }

    private function shortChat(): void
    {
        match (mt_rand(1, 4)) {
            1 => $this->in('Hola')->out('¡Hola! Soy {seller} de {biz}, ¿en qué te puedo ayudar?'),
            2 => $this->in('Perdón, me equivoqué de número')->out('¡No hay problema! Que tengas buen día 😊'),
            3 => $this->in('¿Hasta qué hora están abiertos hoy?')->out('Hoy hasta las 19 h 👍')->in('Gracias!'),
            default => $this->in('¿Hacen factura A?')->out('Sí, hacemos factura A y B.')->in('Joya, gracias'),
        };
    }

    private function support(): void
    {
        $this->in('Hola, buenas. Compré un {short} hace {semanas} semanas y {problem}');
        if (Catalog::chance(0.6)) {
            $this->media('in', 'image', 'img_cliente', 'Mirá');
        }
        if (Catalog::chance(0.3)) {
            $this->audio('in');
        }
        $this->out('Hola {first}, soy {seller} de postventa. Lamento el inconveniente 🙏 ¿Me pasás el número de factura o el DNI del titular?');
        $this->in('Sí, la factura es la {factura}');
        $this->out('Gracias. Te dejo la info de garantía y service 👇');
        $this->media('out', 'document', 'pdf_garantia', 'Garantía y service');
        $this->qaRounds(mt_rand(0, 2));
        $this->out('Te coordinamos visita técnica para el {dia} entre las 9 y las 13 h. ¿Te queda bien?');
        $this->in(Catalog::pick(['Dale, perfecto', 'Ese día trabajo, ¿puede ser por la tarde?', 'Sí, gracias!']));
        if (Catalog::chance(0.3)) {
            $this->out('Te comparto el contacto del técnico así te avisa cuando sale');
            $this->contact('out', 'Técnico Service Sur Hogar');
        }
        if (Catalog::chance(0.7)) {
            $this->session();
            $this->out('Hola {first}, ¿cómo te fue con el técnico?');
            $this->in(Catalog::pick(['Ya quedó funcionando, gracias! 🙌', 'Vino y lo dejó andando joya', 'Todavía no vino nadie 😕']));
            if (Catalog::chance(0.5)) {
                $this->media('in', 'sticker', Catalog::pick(['stk_ok', 'stk_amor']), '');
            }
        }
    }

    private function wholesale(): void
    {
        $stage = $this->ctx['stage'];
        if (in_array($stage, ['partner', 'none'], true)) {
            $stage === 'partner' ? $this->partner() : $this->shortChat();

            return;
        }
        $this->in('Buen día, soy {first} de {empresa}. Necesito cotizar {qty} unidades de {short} para una obra en {city}.');
        if ($stage === 'lead') {
            return;
        }
        $this->out('¡Buen día {first}! Para {qty} unidades te hago {unit} c/u (lista {price}). Total {total}, precio final. ¿Necesitás factura A?');
        $this->in('Sí, factura A. ¿Me mandás la cotización formal?');
        $this->media('out', 'document', 'pdf_presupuesto', 'Cotización mayorista');
        $this->qaRounds(mt_rand(1, 2));
        if ($stage === 'perdido') {
            $this->lost();

            return;
        }
        if (in_array($stage, ['interesado', 'mes'], true)) {
            $this->in('Lo paso a la administración y te confirmo');

            return;
        }
        $this->meeting();
        if (in_array($stage, ['negociacion', 'cierre', 'reserva', 'ganado'], true)) {
            $this->negotiation(true);
        }
        if (in_array($stage, ['cierre', 'reserva', 'ganado'], true)) {
            $this->closing();
        }
        if (in_array($stage, ['reserva', 'ganado'], true)) {
            $this->deposit();
        }
        if ($stage === 'ganado') {
            $this->delivered();
        }
    }

    // ── Primitivas ───────────────────────────────────────────────────────

    private function in(string $text): self
    {
        return $this->push('in', 'text', $text);
    }

    private function out(string $text): self
    {
        return $this->push('out', 'text', $text);
    }

    private function media(string $dir, string $type, string $mediaKey, string $caption): self
    {
        return $this->push($dir, $type, $caption, $mediaKey);
    }

    private function audio(string $dir): self
    {
        return $this->push($dir, 'audio', '', Catalog::pick(['aud_1', 'aud_2']));
    }

    private function contact(string $dir, ?string $name = null): self
    {
        $name ??= Catalog::pick(Catalog::FIRST_NAMES).' '.Catalog::pick(Catalog::LAST_NAMES);
        $parts = explode(' ', $name, 2);
        $phone = Catalog::waPhone(mt_rand(5000000, 9000000), '11');
        $card = [[
            'name' => ['formatted_name' => $name, 'first_name' => $parts[0], 'last_name' => $parts[1] ?? ''],
            'phones' => [['phone' => Catalog::prettyPhone($phone), 'wa_id' => $phone, 'type' => 'CELL']],
        ]];

        return $this->push($dir, 'contacts', '1 contactos compartidos', null, $card);
    }

    private function session(): self
    {
        $this->gap = 'session';

        return $this;
    }

    private function later(): self
    {
        $this->gap = 'later';

        return $this;
    }

    private function push(string $dir, string $type, string $content, ?string $media = null, ?array $contacts = null): self
    {
        $last = end($this->turns);
        $gap = $this->gap !== 'reply' ? $this->gap : (($last && $last['dir'] === $dir) ? 'same' : 'reply');
        if ($this->gap === 'reply' && $last === false) {
            $gap = 'start';
        }
        $this->turns[] = [
            'dir' => $dir,
            'type' => $type,
            'content' => strtr($content, $this->vars),
            'media' => $media,
            'contacts' => $contacts,
            'gap' => $gap,
        ];
        $this->gap = 'reply';

        return $this;
    }
}
