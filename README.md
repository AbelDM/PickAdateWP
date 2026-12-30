# PickAdateWP

**PickAdateWP** es un plugin profesional de WordPress (PHP 7.4–8.4, Vanilla JS ES6+ sin dependencias) que convierte cualquier campo de texto de **Contact Form 7, WPForms, Ninja Forms, Forminator, Formidable Forms, Fluent Forms, Divi, Elementor o Gravity Forms** en un selector de fechas, horas y reservas con motor real de disponibilidad, bloqueo atómico y compatibilidad total con caché Full-Page.

- **Versión actual:** `1.0.0`
- **Autor:** Abel Daza
- **Soporte WhatsApp:** [+51 994447715](https://wa.me/51994447715)
- **Requisitos:** WordPress 6.0+ · PHP 7.4+ (optimizado para PHP 8.1–8.4)
- **Licencia:** GPL-2.0-or-later

---

## Características Principales

### 1. Motor de Disponibilidad y Seguridad Zero-Trust
- **6 modos de reserva configurables por recurso:**
  - `fixed_slots` — Franjas horarias fijas (citas, consultas).
  - `day_based` — Check-in y Check-out por días (hoteles, alojamientos).
  - `flexible_range` — Rango flexible de fecha + hora (alquiler de autos, equipos).
  - `scheduled_sessions` — Sesiones fijas programadas por día (salas, clases).
  - `whole_days` — Días completos únicos o múltiples.
  - `simple` — Selector simple de fecha/hora (cualquier fecha, solo pasadas o solo futuras, con selector rápido de año).
- **Reglas avanzadas:** múltiples turnos por día, ventana de disponibilidad dinámica o fija, intervalos personalizados, aviso mínimo (*Minimum Notice*), buffers antes/después, límites de duración y excepciones de fecha (*Date Overrides*).
- **Bloqueo Atómico + Soft Lock:** transacciones MySQL (`START TRANSACTION` / `SELECT ... FOR UPDATE`) para eliminar *race conditions* y retención temporal (`hold`) mientras el usuario finaliza el formulario o checkout.
- **6 Plantillas Rápidas bajo demanda:** Clínica/Doctor, Salón de Belleza, Hotel/B&B, Alquiler de Autos, Alquiler de Equipos y Sala de Reuniones (el plugin inicia 100 % limpio sin datos ficticios).

### 2. Frontend Zero-Dependency y Compatibilidad Total con Caché
- **Vanilla JS ES6+ accesible:** sin jQuery ni librerías externas, carga condicional estricta, navegación por teclado y atributos ARIA.
- **Temas y personalización:** Light, Dark y Auto, modos Pop-up e Inline, 55+ idiomas automáticos (`Intl.DateTimeFormat`), 19 formatos de fecha, 12h/24h y **Vista Previa en Vivo** en Configuración.
- **REST API cache-safe:** `/wp-json/padwp/v1/availability` con caché transitoria inteligente e invalidación instantánea compatible con WP Rocket, LiteSpeed y Cloudflare.
- **Visual Field Connector:** botón *"Conectar Campos de Fecha"* en la barra de administración de WordPress para vincular cualquier campo de formulario con un clic.
- **Contact Form 7 nativo:** validación server-side obligatoria (`wpcf7_validate_text` / `wpcf7_validate_text*`) y captura atómica en `wpcf7_before_send_mail`.

### 3. Integraciones PRO y Portabilidad
- **Sincronización iCal (`.ics`) bidireccional:** exportación con token secreto revocable e importación vía WP-Cron con **protección SSRF** estricta.
- **Webhooks salientes firmados (`HMAC-SHA256`):** integración en tiempo real con Zapier, Make, n8n, Slack o Google Sheets (`X-PadWP-Signature`).
- **WooCommerce:** vinculación por producto, cálculo dinámico de precio por días/horas, retención Soft Lock y confirmación automática según estado del pedido.
- **Autogestión del cliente + WhatsApp:** shortcode `[pickadate_manage]` y enlaces directos `/?padwp_manage={token}` para cancelar o reprogramar respetando el aviso mínimo, más enlaces rápidos de confirmación por WhatsApp.
- **Portabilidad y Estadísticas:** Import/Export de recursos en JSON, exportación de reservas en CSV protegido contra *CSV Formula Injection* y dashboard de estadísticas agregadas ligeras.
- **Actualizaciones automáticas:** conectado a `https://raw.githubusercontent.com/AbelDM/wp-plugins-updates/main/pickadate-wp/info.json` con caché de 12 h y botón manual **"Buscar actualizaciones"**.

---

## Instalación

1. Descarga `pickadate-wp.zip` desde la sección [Releases](https://github.com/AbelDM/PickAdateWP/releases).
2. En tu panel de WordPress ve a **Plugins → Añadir nuevo → Subir plugin**.
3. Sube el archivo `pickadate-wp.zip` y haz clic en **Activar**.
4. Ve a **PickAdateWP → Recursos** para crear tu primer recurso o aplicar una plantilla rápida.

---

## Shortcodes Disponibles

- Insertar un selector de fecha directamente:
  ```text
  [pickadate resource="1" name="fecha_reserva" placeholder="Selecciona fecha y hora"]
  ```
- Página de autogestión de reservas para clientes:
  ```text
  [pickadate_manage]
  ```

---

## Soporte

Desarrollado por **Abel Daza**.  
Soporte técnico directo por WhatsApp: [+51 994447715](https://wa.me/51994447715)
