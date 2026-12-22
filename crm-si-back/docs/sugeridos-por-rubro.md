# Campos sugeridos por rubro, ciudades y barrios

## Qué es

En Ajustes › Campos › Contactos, debajo de la lista de campos, está la sección **Sugeridos**. Muestra plantillas de campos agrupadas por rubro (hoy: Inmobiliaria y Automotriz). El owner suma una con un clic. El campo que se crea es un `ContactField` común: se renombra, se le sacan o suman opciones, se reordena o se borra como cualquier otro. La plantilla global no cambia.

## Sumar un rubro o un campo (sin código)

1. Editar `database/data/suggested_contact_fields.php`: agregar un rubro con `key`, `label` y `fields`. Cada campo lleva `key` (única entre todos los rubros), `label`, `type` (cualquier `ContactFieldType`) y `options`. Las opciones se muestran en el orden del archivo.
2. Correr `php artisan db:seed --class=ReferenceDataSeeder --force`. También corre solo en cada deploy, porque está dentro de `ProductionSeeder`.

El seeder es idempotente. Lo que está en el archivo manda: si se saca un sugerido o una ciudad del archivo, se borra de la tabla. Los campos que cada tenant ya sumó no se tocan.

## Campo de zona

Un campo `text` con `options.picker = 'zone'` se carga en dos pasos: primero la ciudad y después el barrio de esa ciudad. Si la ciudad no tiene barrios cargados, o el barrio no está en la lista, se escribe a mano. Se guarda como texto `"Barrio, Ciudad"`, así que se filtra, exporta e importa como cualquier texto.

## API de ciudades y barrios

Datos globales, de solo lectura, para cualquier usuario logueado:

- `GET /api/localities?q=` → `{ data: [{ id, name, province, neighborhoods_count }] }`, en el orden del archivo de datos.
- `GET /api/localities/{id}/neighborhoods?q=` → `{ locality: { id, name }, data: [{ id, name }] }`, en el orden cargado.

En el front: `lib/api/localities.ts` (`getLocalities`, `getNeighborhoods`, cacheados por sesión) y el componente `components/ZonePickerInput.tsx`. El campo fijo "ciudad" del contacto puede usar la misma API.

## Ciudades cargadas y fuentes

Archivo: `database/data/localities.php`. Lo genera un script a partir de las descargas de cada fuente; para cambios chicos se puede editar a mano.

Ranking por población: aglomerados urbanos del Censo 2022 de INDEC, tomados del [anexo de aglomerados urbanos de Wikipedia](https://es.wikipedia.org/wiki/Anexo:Aglomerados_urbanos_de_Argentina). Para Olavarría, Zárate, Pergamino y Junín no hay dato de aglomerado: su posición sale de la población por localidad del [anexo de ciudades de la provincia de Buenos Aires](https://es.wikipedia.org/wiki/Anexo:Ciudades_de_la_provincia_de_Buenos_Aires) (datos de INDEC), y la población queda vacía en la tabla.

| Ciudad | Barrios | Fuente |
|---|---|---|
| Mar del Plata | 145 (14 en el orden pedido + 131 oficiales) | [Municipalidad de General Pueyrredon, datos abiertos, Barrios 2024](https://datos.mardelplata.gob.ar/?q=dataset/barrios) |
| Ciudad Autónoma de Buenos Aires | 48 | [GCBA, datos abiertos, Barrios](https://data.buenosaires.gob.ar/dataset/barrios) |
| Gran Buenos Aires | 24 partidos (no barrios) | Definición de INDEC de los 24 partidos del GBA |
| Córdoba | 452 | [Municipalidad de Córdoba, Gobierno Abierto, Barrios de la ciudad](https://gobiernoabierto.cordoba.gob.ar/data/datos-abiertos/categoria/geografia-y-mapas/barrios-de-la-ciudad/118), vía la copia en [OpenDataCordoba/barrios](https://github.com/OpenDataCordoba/barrios) |
| Rosario | 47 | [Municipalidad de Rosario, datos abiertos, Barrios](https://datosabiertos.rosario.gob.ar/dataset/barrios), vía la copia en [OpenDataCordoba/barrios](https://github.com/OpenDataCordoba/barrios) |
| Bahía Blanca | 97 | [Municipalidad de Bahía Blanca, datos abiertos, Barrios oficiales](https://datos.bahia.gob.ar/dataset/barrios) |
| Mendoza, San Miguel de Tucumán, La Plata, Salta, Neuquén, San Juan, San Nicolás de los Arroyos, Tandil, Necochea, Olavarría, Zárate, Pergamino, Junín | sin barrios | No encontré una lista oficial descargable en el tiempo de la tarea. El barrio se escribe a mano. |

### Notas sobre los datos

- **Mar del Plata.** Chauvín, Plaza Colón, Macrocentro, Microcentro, Güemes, Los Troncos, Cerca del mar y Vista al mar no son barrios oficiales del municipio; se cargaron porque Luigi los pidió primero. Después de los 14 pedidos van los 131 oficiales restantes, en orden alfabético.
- **Córdoba y Bahía Blanca.** Las fuentes vienen en mayúsculas y sin tildes. Se pasaron a mayúscula inicial, pero las tildes no se agregaron.
- **Bahía Blanca.** Se descartó un nombre ilegible en la fuente (`B%%D RIVADAVIA`).
- **Rosario.** La fuente repite tres nombres en polígonos distintos (Bella Vista, Parque Casado, Antártida Argentina). Quedan una sola vez cada uno.
- **CABA.** Se escribieron con tilde los nombres que la fuente trae sin tilde (Agronomía, Constitución, Núñez, etc.).
