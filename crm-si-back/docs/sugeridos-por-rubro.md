# Campos sugeridos por rubro, ciudades y barrios

## Qué es

En Ajustes › Campos › Contactos, debajo de la lista de campos, está la sección **Sugeridos**. Muestra plantillas de campos agrupadas por rubro (hoy: Inmobiliaria y Automotriz). El owner suma una con un clic. El campo que se crea es un `ContactField` común: se renombra, se le sacan o suman opciones, se reordena o se borra como cualquier otro. La plantilla global no cambia.

## Sumar un rubro o un campo (sin código)

1. Editar `database/data/suggested_contact_fields.php`: agregar un rubro con `key`, `label` y `fields`. Cada campo lleva `key` (única entre todos los rubros), `label`, `type` (cualquier `ContactFieldType`) y `options`. Las opciones se muestran en el orden del archivo.
2. Correr `php artisan db:seed --class=ReferenceDataSeeder --force`. También corre solo en cada deploy, porque está dentro de `ProductionSeeder`.

El seeder es idempotente. Lo que está en el archivo manda: si se saca un sugerido o una ciudad del archivo, se borra de la tabla. Los campos que cada tenant ya sumó no se tocan.

## Campo de zona

Un campo `text` con `options.picker = 'zone'` se carga en dos pasos: primero la ciudad y después el barrio de esa ciudad. Se guarda como texto `"Barrio, Ciudad"`, así que se filtra, exporta e importa como cualquier texto.

El panel de barrios (`components/zone/NeighborhoodPanel.tsx`) tiene:

- Búsqueda con lupa y "+": filtra mientras escribís y, si el barrio no existe, lo agrega para la empresa (tabla `custom_neighborhoods`).
- Cuatro órdenes: **Favs | Relevantes | A-Z | Z-A**. Abre en Favs si el usuario tiene favoritos; si no, en Relevantes.
- Estrella para marcar favoritos y arrastre para ordenarlos (solo en la vista Favs, sin búsqueda).

Si la ciudad se escribió a mano (no está en la tabla), el barrio también se escribe a mano.

## Barrios favoritos

Tablas `neighborhood_favorites` (por empresa, ciudad y usuario; `user_id` nulo = favoritos del equipo) y `neighborhood_favorite_owners` (usuarios con favoritos propios). Lógica en `app/Services/NeighborhoodFavoritesService.php`. Hay tres alcances:

| Alcance | Quién | Qué edita |
|---|---|---|
| `default` | Quien tiene `contact_fields.manage` (Owner y Admin) | Los favoritos y el orden del equipo, que ven todos. Puede quitar favoritos del equipo. |
| `personal` | El resto (por defecto) | Su orden y sus favoritos extra, encima de los del equipo. No puede quitar los del equipo (aparecen con candado). |
| `own` | Vendedores habilitados en Ajustes › Campos › Barrios favoritos | Su propia lista; no hereda la del equipo. |

Si el owner quita un favorito del equipo, desaparece también de las listas personales. Si suma uno, aparece al final de cada lista personal.


## API de ciudades y barrios

Datos globales, de solo lectura, para cualquier usuario logueado:

- `GET /api/localities?q=` → `{ data: [{ id, name, province, neighborhoods_count }] }`, en el orden del archivo de datos.
- `GET /api/localities/{id}/neighborhoods?q=` → `{ locality: { id, name }, data: [{ id, name, custom }] }`: primero los oficiales en el orden Relevantes, después los agregados por la empresa (`id: null`, `custom: true`).
- `POST /api/localities/{id}/neighborhoods` `{ name }` → agrega un barrio para la empresa. Si ya existe (oficial o agregado) devuelve el existente con 200; si es nuevo, 201.
- `GET /api/localities/{id}/favorites` → `{ scope, can_manage_default, data: [{ name, locked }] }`.
- `PUT /api/localities/{id}/favorites` `{ names: [...] }` → guarda la lista y el orden en el alcance del usuario.
- `GET /api/neighborhood-favorites/owners` y `PUT /api/neighborhood-favorites/owners/{user}` `{ enabled }` → quién tiene favoritos propios. Solo con `contact_fields.manage`.

En el front: `lib/api/localities.ts` (`getLocalities`, `getNeighborhoods`, `getFavorites`, cacheados por sesión; `addNeighborhood`, `saveFavorites`, `getFavoriteOwners`, `setFavoriteOwner`) y los componentes `components/ZonePickerInput.tsx`, `components/zone/NeighborhoodPanel.tsx` y `components/config/NeighborhoodFavoritesOwnersCard.tsx`. El campo fijo "ciudad" del contacto puede usar la misma API.

## Ciudades cargadas y fuentes

Archivo: `database/data/localities.php`. Lo genera un script a partir de las descargas de cada fuente; para cambios chicos se puede editar a mano.

Ranking por población: aglomerados urbanos del Censo 2022 de INDEC, tomados del [anexo de aglomerados urbanos de Wikipedia](https://es.wikipedia.org/wiki/Anexo:Aglomerados_urbanos_de_Argentina). Para Olavarría, Zárate, Pergamino y Junín no hay dato de aglomerado: su posición sale de la población por localidad del [anexo de ciudades de la provincia de Buenos Aires](https://es.wikipedia.org/wiki/Anexo:Ciudades_de_la_provincia_de_Buenos_Aires) (datos de INDEC), y la población queda vacía en la tabla.

| Ciudad | Barrios | Fuente |
|---|---|---|
| Mar del Plata | 147 (orden Relevantes, ver abajo) | [Municipalidad de General Pueyrredon, datos abiertos, Barrios 2024](https://datos.mardelplata.gob.ar/?q=dataset/barrios) |
| Ciudad Autónoma de Buenos Aires | 48 | [GCBA, datos abiertos, Barrios](https://data.buenosaires.gob.ar/dataset/barrios) |
| Gran Buenos Aires | 24 partidos (no barrios) | Definición de INDEC de los 24 partidos del GBA |
| Córdoba | 452 | [Municipalidad de Córdoba, Gobierno Abierto, Barrios de la ciudad](https://gobiernoabierto.cordoba.gob.ar/data/datos-abiertos/categoria/geografia-y-mapas/barrios-de-la-ciudad/118), vía la copia en [OpenDataCordoba/barrios](https://github.com/OpenDataCordoba/barrios) |
| Rosario | 47 | [Municipalidad de Rosario, datos abiertos, Barrios](https://datosabiertos.rosario.gob.ar/dataset/barrios), vía la copia en [OpenDataCordoba/barrios](https://github.com/OpenDataCordoba/barrios) |
| Bahía Blanca | 97 | [Municipalidad de Bahía Blanca, datos abiertos, Barrios oficiales](https://datos.bahia.gob.ar/dataset/barrios) |
| Mendoza, San Miguel de Tucumán, La Plata, Salta, Neuquén, San Juan, San Nicolás de los Arroyos, Tandil, Necochea, Olavarría, Zárate, Pergamino, Junín | sin barrios | No encontré una lista oficial descargable en el tiempo de la tarea. El barrio se escribe a mano. |

### Notas sobre los datos

- **Mar del Plata, orden Relevantes.** Es la misma lista para todas las empresas. La arma `classify_mdp.py` (fuera del repo) cruzando los polígonos oficiales de barrios con las avenidas y rutas de OpenStreetMap. Grupos, en este orden:
  1. Top: Chauvín, Plaza Colón, Plaza Mitre, Macrocentro, Microcentro, Güemes (área entre Av. Libertad, Av. Independencia, Av. Juan José Paso y la costa), Los Troncos, Playa Grande, Varese, Lomas de Stella Maris y San Carlos. Siguen Cerca del mar y Vista al mar.
  2. La Perla, Villa Primera, Nueva Pompeya, Parque Luro y Los Pinares.
  3. Entre Av. Constitución y Acevedo, de la costa a Carballo: Constitución, Caisamar y Zacagnini. Acevedo es paralela a Constitución, unas 6 cuadras al norte, y no está en OpenStreetMap con ese nombre: se usa una franja de 650 m desde Constitución y entra el barrio con al menos el 30 % de su superficie en ella.
  4. De Av. Independencia a Av. Jara, entre Av. Libertad y Av. Juan B. Justo.
  5. El resto: primero lo que queda del área del grupo 1 y después por distancia a Plaza San Martín.
  6. Zonas de ruta: Ruta 11 (hasta Chapadmalal), Ruta 2, Ruta 226, Batán, Sierra de los Padres, Estación Camet, Estación Chapadmalal y Santa Clara del Mar (partido de Mar Chiquita).
  
  Si un barrio cae en dos grupos, va en el primero. Chauvín, Plaza Colón, Macrocentro, Microcentro, Güemes, Los Troncos, Varese, Cerca del mar, Vista al mar y Santa Clara del Mar no son barrios oficiales del municipio.
- **Córdoba y Bahía Blanca.** Las fuentes vienen en mayúsculas y sin tildes. Se pasaron a mayúscula inicial, pero las tildes no se agregaron.
- **Bahía Blanca.** Se descartó un nombre ilegible en la fuente (`B%%D RIVADAVIA`).
- **Rosario.** La fuente repite tres nombres en polígonos distintos (Bella Vista, Parque Casado, Antártida Argentina). Quedan una sola vez cada uno.
- **CABA.** Se escribieron con tilde los nombres que la fuente trae sin tilde (Agronomía, Constitución, Núñez, etc.).
