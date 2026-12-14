<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>CanchaLibre | Reservas</title>
  <link rel="preload" as="image" href="{{ asset('images/portada-cancha.png') }}">
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
  @include('icons')
  <div id="booking-app" data-api="{{ url('/api') }}">
    <header class="topbar">
      <div class="wrap topbar-inner">
        <a class="brand" href="/" aria-label="CanchaLibre inicio">
          <svg aria-hidden="true"><use href="#i-mark"/></svg>
          <span>Cancha<span>Libre</span></span>
        </a>
        <nav aria-label="Principal">
          <a href="#canchas" aria-current="location">Canchas</a>
          <a href="#mis-reservas" id="my-bookings-link" aria-label="Mis reservas">
            <svg class="icon" aria-hidden="true"><use href="#i-calendar"/></svg><span>Mis reservas</span>
          </a>
          <a href="#administracion" id="admin-link" aria-label="Administración" hidden>
            <svg class="icon" aria-hidden="true"><use href="#i-all"/></svg><span>Administración</span>
          </a>
        </nav>
        <div class="account" id="account-area">
          <button class="button button-plain" id="open-login">
            <svg class="icon" aria-hidden="true"><use href="#i-person"/></svg>Ingresar
          </button>
          <button class="button button-dark" id="open-register">Crear cuenta</button>
          <span class="user-chip" hidden></span>
          <button class="button button-outline" id="logout" hidden>Cerrar sesión</button>
        </div>
      </div>
    </header>

    <main class="wrap">
      <section class="hero" aria-labelledby="welcome">
        <img class="hero-field" src="{{ asset('images/portada-cancha.png') }}" alt="" fetchpriority="high">
        <div class="hero-copy">
          <h1 id="welcome">La cancha ideal.<br><em>En el momento perfecto.</em></h1>
          <p>Fútbol, básquet y pádel con reservas por hora.</p>
          <a class="button button-lime" href="#canchas">
            Explorar canchas <svg class="icon" aria-hidden="true"><use href="#i-arrow"/></svg>
          </a>
        </div>
      </section>

      <section class="content-section" id="canchas" aria-labelledby="catalog-title">
        <div class="catalog-bar">
          <h2 id="catalog-title">Canchas</h2>
          <div class="filters" role="group" aria-label="Filtrar por deporte">
            @foreach (['all' => 'Todas', 'futbol' => 'Fútbol', 'basket' => 'Básquet', 'padel' => 'Pádel'] as $sport => $name)
              <button class="filter" data-sport="{{ $sport }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" aria-controls="court-grid">
                <svg class="icon" aria-hidden="true"><use href="#i-{{ $sport }}"/></svg>{{ $name }}
              </button>
            @endforeach
          </div>
          <label class="search-box">
            <svg class="icon" aria-hidden="true"><use href="#i-search"/></svg>
            <input id="court-search" type="search" placeholder="Buscar cancha" aria-label="Buscar cancha o sede" aria-controls="court-grid">
          </label>
        </div>
        <div id="court-grid" class="court-grid" aria-live="polite">
          <div class="loading-card">Cargando canchas…</div>
        </div>
        <template id="court-card">
          <article class="court-card">
            <div class="court-visual">
              <img class="court-photo" loading="lazy" decoding="async" alt="">
            </div>
            <div class="court-body">
              <h3></h3>
              <div class="court-meta">
                <span><svg class="icon" aria-hidden="true"><use href="#i-pin"/></svg><span class="venue"></span></span>
                <span><svg class="icon" aria-hidden="true"><use href="#i-group"/></svg><span class="capacity"></span></span>
              </div>
              <div class="court-actions">
                <span class="price"><strong></strong><small> / hora</small></span>
                <button class="button reserve-trigger">
                  Ver horarios <svg class="icon" aria-hidden="true"><use href="#i-arrow"/></svg>
                </button>
              </div>
            </div>
          </article>
        </template>
      </section>

      <section class="content-section bookings-section" id="mis-reservas" aria-labelledby="bookings-title">
        <div class="section-heading">
          <h2 id="bookings-title">Mis reservas</h2>
          <button class="button button-outline" id="refresh-bookings" hidden>Actualizar reservas</button>
        </div>
        <div class="signin-prompt">
          <svg class="icon" aria-hidden="true"><use href="#i-calendar"/></svg>
          <p>Ingresa para ver tus reservas, cambiar el horario o cancelar.</p>
          <button class="button button-dark" id="bookings-login">Ingresar</button>
        </div>
        <div id="bookings-list" class="bookings-list" aria-live="polite" hidden></div>
      </section>

      <section class="content-section admin-section" id="administracion" aria-labelledby="admin-title" hidden>
        <div class="section-heading">
          <h2 id="admin-title">Administración</h2>
          <button class="button button-outline" id="download-report">Descargar reporte CSV</button>
        </div>
        <div class="admin-grid">
          <form id="court-form" class="panel-form">
            <h3>Nueva cancha</h3>
            <label>Sede<select name="venue_id" id="venue-select" required></select></label>
            <label>Nombre<input name="name" required maxlength="120" placeholder="Cancha principal"></label>
            <label>Deporte
              <select name="sport">
                <option value="futbol">Fútbol</option>
                <option value="padel">Pádel</option>
                <option value="basket">Básquet</option>
              </select>
            </label>
            <label>Capacidad<input name="capacity" type="number" min="1" value="10" required></label>
            <button class="button button-dark">Guardar cancha</button>
          </form>
          <form id="block-form" class="panel-form">
            <h3>Bloquear horario</h3>
            <label>Cancha<select name="court_id" id="block-court-select" required></select></label>
            <label>Inicio<input name="starts_at" type="datetime-local" required></label>
            <label>Fin<input name="ends_at" type="datetime-local" required></label>
            <label>Motivo<input name="reason" maxlength="250" required placeholder="Mantenimiento"></label>
            <button class="button button-dark">Crear bloqueo</button>
          </form>
          <form id="tariff-form" class="panel-form">
            <h3>Actualizar tarifa</h3>
            <label>Cancha<select name="court_id" id="tariff-court-select" required></select></label>
            <label>Precio por hora (USD)<input name="price_per_hour" type="number" min="0" step="0.01" required></label>
            <label>Vigente desde
              <input name="effective_from" id="tariff-effective-from" type="date" required>
              <small class="field-hint">Elige hoy o una fecha posterior.</small>
            </label>
            <button class="button button-dark">Guardar tarifa</button>
          </form>
          <div class="panel-form report-panel">
            <h3>Reservas recientes</h3>
            <div id="admin-report"></div>
          </div>
        </div>
      </section>
    </main>
    <footer>
      <div class="wrap footer-inner">
        <a class="brand" href="/" aria-label="CanchaLibre inicio">
          <svg aria-hidden="true"><use href="#i-mark"/></svg>
          <span>Cancha<span>Libre</span></span>
        </a>
        <span>© {{ now()->year }} CanchaLibre</span>
      </div>
    </footer>
  </div>

  <dialog id="auth-dialog" aria-labelledby="auth-title" aria-describedby="auth-intro">
    <form method="dialog" class="dialog-close">
      <button aria-label="Cerrar"><svg class="icon" aria-hidden="true"><use href="#i-close"/></svg></button>
    </form>
    <svg class="dialog-mark" aria-hidden="true"><use href="#i-mark"/></svg>
    <h2 id="auth-title">Iniciar sesión</h2>
    <p class="dialog-intro" id="auth-intro"></p>
    <form id="auth-form">
      <div id="name-field" hidden><label>Nombre<input name="name" maxlength="120" autocomplete="name" placeholder="Tu nombre"></label></div>
      <label>Correo electrónico<input name="email" type="email" autocomplete="email" placeholder="tu@correo.com" required></label>
      <label>Contraseña<input name="password" type="password" autocomplete="current-password" placeholder="Tu contraseña" required minlength="10"></label>
      <div id="confirm-field" hidden><label>Confirmar contraseña<input name="password_confirmation" type="password" autocomplete="new-password" placeholder="Repite tu contraseña" minlength="10"></label></div>
      <p id="auth-error" class="form-error" role="alert"></p>
      <button class="button button-dark" id="auth-submit">Ingresar</button>
    </form>
    <div class="switch-mode"><span></span> <button class="text-button" id="switch-auth"></button></div>
  </dialog>

  <dialog id="booking-dialog" aria-labelledby="booking-title" aria-describedby="booking-intro">
    <form method="dialog" class="dialog-close">
      <button aria-label="Cerrar"><svg class="icon" aria-hidden="true"><use href="#i-close"/></svg></button>
    </form>
    <h2 id="booking-title">Elige tu horario</h2>
    <div class="booking-court">
      <img alt="" width="72" height="56">
      <div><strong id="booking-court-name"></strong><p id="booking-intro"></p></div>
    </div>
    <form id="booking-form">
      <input type="hidden" name="court_id">
      <label>Fecha<input type="date" name="date" required></label>
      <label>Hora disponible<select name="slot" required></select></label>
      <p id="booking-error" class="form-error" role="alert"></p>
      <button class="button button-dark" id="booking-submit">Confirmar reserva</button>
    </form>
  </dialog>
  <div id="toast" class="toast" role="status" aria-live="polite"></div>
</body>
</html>
