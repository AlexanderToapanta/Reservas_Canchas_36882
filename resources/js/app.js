import './bootstrap';

const root=document.querySelector('#booking-app');
if(root){
const api=root.dataset.api, $=s=>document.querySelector(s), grid=$('#court-grid'), tokenKey='cancha.jwt', profileKey='cancha.profile';
let courts=[],sport='all',authMode='login',selectedCourt=null,toastTimer;
const token=()=>sessionStorage.getItem(tokenKey), profile=()=>JSON.parse(sessionStorage.getItem(profileKey)||'null');
function notify(message,error=false){const t=$('#toast');t.textContent=message;t.className=`toast show${error?' error':''}`;clearTimeout(toastTimer);toastTimer=setTimeout(()=>t.className='toast',3500)}
async function request(path,{method='GET',body,auth=true,headers={}}={}){const h={Accept:'application/json',...headers};if(body)h['Content-Type']='application/json';if(auth&&token())h.Authorization=`Bearer ${token()}`;const res=await fetch(api+path,{method,headers:h,body:body?JSON.stringify(body):undefined});if(res.status===204)return null;const type=res.headers.get('content-type')||'';const data=type.includes('json')?await res.json():await res.text();if(!res.ok){const e=new Error(data?.message||`Error ${res.status}`);e.status=res.status;e.code=data?.code;throw e}return data}
function escapeHtml(v=''){return String(v).replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]))}
const norm=s=>String(s||'').normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLowerCase();
function sportName(s){return ({futbol:'Fútbol',padel:'Pádel',basket:'Básquet'})[s]||s}

const photos = {
  futbol: ['/images/cancha-futbol.png'],
  padel: ['/images/cancha-padel.png'],
  basket: ['/images/cancha-basquet-1.png', '/images/cancha-basquet-2.png'],
};

// Assign photos to the full catalog so filtering never changes a court's photo.
function withPhotos(data) {
  const counts = new Map();
  return data.map(court => {
    const index = counts.get(court.sport) ?? 0;
    counts.set(court.sport, index + 1);
    const images = photos[court.sport] || [];
    const photo = images.length ? images[index % images.length] : '/images/portada-cancha.png';
    return { ...court, photo };
  });
}

function tariff(court) {
  const rate = court.tariffs?.[0];
  if (!rate) return 'Consultar';
  const price = Number(rate.price_per_hour);
  const amount = price.toFixed(Number.isInteger(price) ? 0 : 2);
  return !rate.currency || rate.currency === 'USD' ? '$' + amount : amount + ' ' + rate.currency;
}

const cardTemplate = $('#court-card');
function courtCard(court) {
  const card = cardTemplate.content.firstElementChild.cloneNode(true);
  card.querySelector('img').src = court.photo;
  card.querySelector('h3').textContent = court.name;
  card.querySelector('.venue').textContent = court.venue?.name || 'Complejo deportivo';
  const capacity = card.querySelector('.capacity');
  capacity.textContent = court.capacity + (court.capacity === 1 ? ' persona' : ' personas');
  card.querySelector('.price strong').textContent = tariff(court);
  card.querySelector('.price small').hidden = !court.tariffs?.length;
  const trigger = card.querySelector('.reserve-trigger');
  trigger.setAttribute('aria-label', 'Ver horarios de ' + court.name);
  if (!token()) trigger.title = 'Inicia sesión para reservar';
  trigger.onclick = () => token() ? openBooking(court.id) : showAuth('login');
  return card;
}

function renderCourts() {
  const query = norm($('#court-search').value.trim());
  const list = courts.filter(court => {
    if (sport !== 'all' && court.sport !== sport) return false;
    const terms = [court.name, court.sport, sportName(court.sport), court.venue?.name, court.venue?.address];
    return norm(terms.join(' ')).includes(query);
  });
  if (list.length) {
    grid.replaceChildren(...list.map(courtCard));
  } else {
    grid.innerHTML = '<p class="empty-state">No hay canchas que coincidan con tu búsqueda.</p>';
  }
}

async function loadCourts() {
  grid.innerHTML = '<div class="loading-card">Cargando canchas…</div>';
  try {
    const { data } = await request('/courts', { auth: false });
    courts = withPhotos(data);
    renderCourts();
    populateAdmin();
  } catch (error) {
    grid.innerHTML = `<div class="empty-state">No se pudo cargar el catálogo. ${escapeHtml(error.message)}</div>`;
  }
}

const filters = document.querySelectorAll('.filters button');
filters.forEach(button => {
  button.onclick = () => {
    filters.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
    sport = button.dataset.sport;
    renderCourts();
  };
});
$('#court-search').oninput = renderCourts;

function markSection() {
  const links = document.querySelectorAll('.topbar nav a');
  const active = Array.from(links).find(link => !link.hidden && link.hash === location.hash) || links[0];
  links.forEach(link => link.removeAttribute('aria-current'));
  active.setAttribute('aria-current', 'location');
}
window.addEventListener('hashchange', markSection);

function setAuth() {
  const user = profile();
  const isAdmin = user?.role === 'admin';
  $('#open-login').hidden = $('#open-register').hidden = !!user;
  $('.user-chip').hidden = $('#logout').hidden = !user;
  $('.user-chip').textContent = user?.name.split(' ')[0] || '';
  $('#my-bookings-link').hidden = $('#mis-reservas').hidden = isAdmin;
  $('.signin-prompt').hidden = !!user;
  $('#refresh-bookings').hidden = $('#bookings-list').hidden = !user;
  $('#admin-link').hidden = $('#administracion').hidden = !isAdmin;
  markSection();
  if (isAdmin) loadReport();
  else if (user) loadBookings();
  else $('#bookings-list').replaceChildren();
}

$('#logout').onclick = () => {
  sessionStorage.removeItem(tokenKey);
  sessionStorage.removeItem(profileKey);
  setAuth();
  notify('Sesión cerrada');
  loadCourts();
};

function showAuth(mode) {
  authMode = mode;
  const login = mode === 'login';
  const fields = $('#auth-form').elements;
  $('#auth-error').textContent = '';
  $('#auth-title').textContent = login ? 'Iniciar sesión' : 'Crear cuenta';
  $('#auth-intro').textContent = login
    ? 'Ingresa para reservar o cambiar tus horarios.'
    : 'Usa una contraseña de al menos 10 caracteres con letras y números.';
  $('#auth-submit').textContent = login ? 'Ingresar' : 'Crear mi cuenta';
  $('#auth-submit').disabled = false;
  $('#name-field').hidden = $('#confirm-field').hidden = login;
  fields.namedItem('name').disabled = fields.password_confirmation.disabled = login;
  fields.namedItem('name').required = fields.password_confirmation.required = !login;
  fields.password.autocomplete = login ? 'current-password' : 'new-password';
  $('.switch-mode span').textContent = login ? '¿Aún no tienes cuenta?' : '¿Ya tienes cuenta?';
  $('#switch-auth').textContent = login ? 'Crear cuenta' : 'Iniciar sesión';
  const dialog = $('#auth-dialog');
  if (!dialog.open) dialog.showModal();
  (login ? fields.email : fields.namedItem('name')).focus();
}

$('#open-login').onclick = $('#bookings-login').onclick = () => showAuth('login');
$('#open-register').onclick = () => showAuth('register');
$('#switch-auth').onclick = () => showAuth(authMode === 'login' ? 'register' : 'login');

$('#auth-form').onsubmit=async e=>{e.preventDefault();const f=new FormData(e.currentTarget),data=Object.fromEntries(f),submit=$('#auth-submit');$('#auth-error').textContent='';submit.disabled=true;submit.textContent=authMode==='login'?'Ingresando…':'Creando cuenta…';try{if(authMode==='register'){await request('/register',{method:'POST',body:{name:data.name,email:data.email,password:data.password,password_confirmation:data.password_confirmation},auth:false});notify('Cuenta creada. Ya puedes iniciar sesión.');showAuth('login');return}const result=await request('/login',{method:'POST',body:{email:data.email,password:data.password},auth:false});sessionStorage.setItem(tokenKey,result.access_token);const me=await request('/me');sessionStorage.setItem(profileKey,JSON.stringify(me));sessionStorage.setItem('cancha.refresh-after-login','1');window.location.reload()}catch(err){$('#auth-error').textContent=err.message;submit.disabled=false;submit.textContent=authMode==='login'?'Ingresar':'Crear mi cuenta'}};

let editingReservationId = null;

function openBooking(id, reservation = null) {
  selectedCourt = courts.find(court => court.id === id);
  if (!selectedCourt) return;
  editingReservationId = reservation?.id || null;
  $('#booking-title').textContent = editingReservationId ? 'Editar horario' : 'Elige tu horario';
  $('.booking-court img').src = selectedCourt.photo;
  $('#booking-court-name').textContent = selectedCourt.name;
  $('#booking-intro').textContent = selectedCourt.venue?.name || 'Complejo deportivo';
  $('#booking-submit').textContent = editingReservationId ? 'Guardar nuevo horario' : 'Confirmar reserva';
  const fields = $('#booking-form').elements;
  fields.date.min = new Date().toISOString().slice(0, 10);
  fields.date.value = reservation ? new Date(reservation.starts_at).toLocaleDateString('en-CA') : fields.date.min;
  fields.court_id.value = id;
  $('#booking-error').textContent = '';
  $('#booking-dialog').showModal();
  loadSlots();
}

async function loadSlots(){const f=$('#booking-form'),date=f.elements.date.value,sel=f.elements.slot;sel.innerHTML='<option>Cargando horarios…</option>';try{const result=await request(`/courts/${selectedCourt.id}/availability?date=${encodeURIComponent(date)}`,{auth:false});sel.innerHTML=result.slots.length?result.slots.map(s=>`<option value="${escapeHtml(s.starts_at_utc)}|${escapeHtml(s.ends_at_utc)}">${new Date(s.starts_at_local).toLocaleTimeString('es-EC',{hour:'2-digit',minute:'2-digit'})} · $${Number(s.price).toFixed(2)}</option>`).join(''):'<option value="">No hay horarios disponibles</option>'}catch(e){sel.innerHTML='<option value="">No se pudo consultar</option>';$('#booking-error').textContent=e.message}}
$('#booking-form').elements.date.onchange=loadSlots;
$('#booking-form').onsubmit=async e=>{e.preventDefault();const [starts_at,ends_at]=e.currentTarget.elements.slot.value.split('|'),isEditing=Boolean(editingReservationId);if(!starts_at){$('#booking-error').textContent='Selecciona una franja disponible.';return}try{const r=isEditing?await request(`/reservations/${editingReservationId}`,{method:'PUT',body:{starts_at,ends_at}}):await request('/reservations',{method:'POST',body:{court_id:Number(e.currentTarget.elements.court_id.value),starts_at,ends_at},headers:{'Idempotency-Key':crypto.randomUUID()}});$('#booking-dialog').close();editingReservationId=null;notify(isEditing?'Horario de reserva actualizado':`Reserva confirmada · ${r.data.code}`);loadCourts();loadBookings()}catch(err){$('#booking-error').textContent=err.message;notify(err.message,true)}};
async function loadBookings(){if(!token())return;const box=$('#bookings-list');box.innerHTML='<div class="loading-card">Cargando tus reservas…</div>';try{const {data}=await request('/reservations');box.innerHTML=data.length?data.map(r=>`<article class="booking-row"><div><strong>${escapeHtml(r.court?.name||'Cancha')}</strong><small>${new Date(r.starts_at).toLocaleString('es-EC')} · ${escapeHtml(r.code)}</small></div><span class="status ${r.status==='cancelled'?'cancelled':''}">${r.status==='confirmed'?'Confirmada':'Cancelada'}</span>${r.status==='confirmed'?`<button class="button button-outline edit-booking" data-id="${r.id}">Editar horario</button><button class="button button-outline cancel-booking" data-id="${r.id}">Cancelar</button>`:''}</article>`).join(''):'<div class="empty-state">Todavía no tienes reservas.</div>';box.querySelectorAll('.edit-booking').forEach(b=>b.onclick=()=>{const r=data.find(item=>item.id===Number(b.dataset.id));if(r)openBooking(r.court_id,r)});box.querySelectorAll('.cancel-booking').forEach(b=>b.onclick=async()=>{if(!confirm('¿Cancelar esta reserva?'))return;try{await request(`/reservations/${b.dataset.id}`,{method:'DELETE'});notify('Reserva cancelada');loadBookings();loadCourts()}catch(err){notify(err.message,true)}})}catch(e){box.innerHTML=`<div class="empty-state">${escapeHtml(e.message)}</div>`}}
$('#refresh-bookings').onclick=loadBookings;
async function populateAdmin(){if(profile()?.role!=='admin'||!token())return;try{const [venues,c]=await Promise.all([request('/admin/venues'),request('/admin/courts')]);$('#venue-select').innerHTML=venues.data.map(v=>`<option value="${v.id}">${escapeHtml(v.name)}</option>`).join('');const opts=c.data.map(v=>`<option value="${v.id}">${escapeHtml(v.name)}</option>`).join('');$('#block-court-select').innerHTML=opts;$('#tariff-court-select').innerHTML=opts}catch(e){notify(e.message,true)}}
$('#court-form').onsubmit=async e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.currentTarget));d.venue_id=Number(d.venue_id);d.capacity=Number(d.capacity);d.is_active=true;try{await request('/admin/courts',{method:'POST',body:d});notify('Cancha creada');e.currentTarget.reset();loadCourts();populateAdmin()}catch(err){notify(err.message,true)}};
$('#block-form').onsubmit=async e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.currentTarget)),id=d.court_id;delete d.court_id;try{await request(`/admin/courts/${id}/blocks`,{method:'POST',body:d});notify('Horario bloqueado');e.currentTarget.reset();loadCourts()}catch(err){notify(err.message,true)}};
const tariffDate=$('#tariff-form [name=effective_from]');tariffDate.min=new Date().toLocaleDateString('en-CA');
$('#tariff-form').onsubmit=async e=>{e.preventDefault();const d=Object.fromEntries(new FormData(e.currentTarget)),id=d.court_id;delete d.court_id;d.price_per_hour=Number(d.price_per_hour);try{await request(`/admin/courts/${id}/tariffs`,{method:'POST',body:d});notify('Tarifa guardada');loadCourts();populateAdmin()}catch(err){notify(err.message,true)}};
async function loadReport(){if(profile()?.role!=='admin')return;try{const {data}=await request('/admin/reports');$('#admin-report').innerHTML=data.length?data.slice(0,8).map(r=>`<div class="report-item"><span>${escapeHtml(r.court.name)} · ${escapeHtml(r.user.email)}</span><small>${new Date(r.starts_at).toLocaleDateString('es-EC')} · ${r.status}</small></div>`).join(''):'<div class="empty-state">Sin reservas para mostrar.</div>'}catch(e){$('#admin-report').textContent=e.message}}
$('#download-report').onclick=async()=>{try{const res=await fetch(api+'/admin/reports.csv',{headers:{Authorization:`Bearer ${token()}`}});if(!res.ok)throw new Error('No se pudo descargar el reporte');const blob=await res.blob(),url=URL.createObjectURL(blob),a=document.createElement('a');a.href=url;a.download='reservas.csv';a.click();URL.revokeObjectURL(url)}catch(e){notify(e.message,true)}};
setAuth();loadCourts();
}
