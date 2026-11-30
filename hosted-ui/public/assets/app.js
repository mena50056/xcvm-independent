const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
const basePath = $('meta[name="horus-ui-base"]')?.content || '';
if (basePath) document.title = `حورس — ${basePath.slice(1)} — إدارة البث`;
const state = { csrf: '', page: 1, limit: 25, selected: new Set(), items: [], options: null, identity: null, catalogPage: 1, previewTimer: null, player: null, loading: false };
const messages = { INVALID_LOGIN: 'بيانات الدخول غير صحيحة أو اشتراك الواجهة غير نشط.', LOGIN_RATE_LIMIT: 'محاولات دخول كثيرة. انتظر 15 دقيقة.', LOGIN_OR_SUBSCRIPTION_REQUIRED: 'انتهت الجلسة أو اشتراك الواجهة. سجّل الدخول مجددًا.', INVALID_CSRF: 'انتهت صلاحية الجلسة. حدّث الصفحة ثم حاول مجددًا.', MAIN_UNREACHABLE_CHECK_STATE_BEFORE_RETRY: 'تعذر الاتصال بالمين. راجع حالة القناة قبل تكرار الإجراء.', PERMISSION_DENIED: 'حساب الأدمن لا يملك صلاحية هذا الإجراء.', OPERATION_FORBIDDEN: 'هذا الإجراء غير مفعّل في رابط المين.', ACTOR_DISABLED: 'تم تعطيل حساب الأدمن المرتبط.', STREAM_CONTROL_FAILED: 'لم يؤكد السيرفر قبول أمر التشغيل. راجع اتصال اللود.', STREAM_SAVE_REJECTED: 'رفض المين حفظ الإعدادات. راجع المصدر وتوزيع السيرفرات.', SOURCE_REQUIRED: 'أضف مصدرًا واحدًا على الأقل.', INVALID_SOURCE: 'راجع روابط مصادر القناة.', IMPORT_MAX_200: 'الحد الأقصى 200 قناة في الدفعة.', PROBE_NO_MEDIA: 'لم يعثر السيرفر على صوت أو صورة في المصدر.', CATALOG_NOT_READY: 'دليل المصادر غير جاهز. اضغط تحديث الدليل ثم انتظر.', RESULT_UNCERTAIN_REVIEW_STATE: 'نتيجة الطلب غير مؤكدة. راجع القنوات قبل تكراره.' };
function human(error) { return messages[error.message] || `تعذر إتمام العملية (${error.message}).`; }
let noticeTimer;
function notify(text) { const dialog = $$('dialog[open]').at(-1); if (dialog) { let local = $('[data-notice]', dialog); if (!local) { local = element('p', undefined, 'error'); local.dataset.notice = ''; local.setAttribute('role', 'status'); $('.dialog-body', dialog).append(local); } local.textContent = text; return; } const n = $('#notice'); n.textContent = text; n.classList.add('visible'); clearTimeout(noticeTimer); noticeTimer = setTimeout(() => n.classList.remove('visible'), 7000); }
function element(tag, text, className) { const n = document.createElement(tag); if (text !== undefined) n.textContent = text; if (className) n.className = className; return n; }
async function api(path, data) {
  const options = data === undefined ? { cache: 'no-store' } : { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf }, body: JSON.stringify(data), cache: 'no-store' };
  let response; try { response = await fetch(basePath + path, options); } catch { throw new Error('MAIN_UNREACHABLE_CHECK_STATE_BEFORE_RETRY'); }
  let result; try { result = await response.json(); } catch { throw new Error('INVALID_SERVER_RESPONSE'); }
  if (!response.ok || !result.ok) { if (response.status === 401 && path !== '/api/login') showLogin(); throw new Error(result.error || 'REQUEST_FAILED'); }
  return result.data;
}
function rpc(operation, params = {}, requestId = crypto.randomUUID()) { return api('/api/rpc', { operation, params, request_id: requestId }); }
async function busy(button, action, target) {
  const was = button.disabled; button.disabled = true; button.setAttribute('aria-busy', 'true');
  try { await action(); } catch (error) { if (target) target.textContent = human(error); else notify(human(error)); } finally { button.disabled = was; button.removeAttribute('aria-busy'); }
}
function capable(op) { return state.identity?.capabilities.includes(op); }
function showLogin() { $$('dialog[open]').forEach(d => d.close()); $('#workspace').hidden = true; $('#pending-view').hidden = true; $('#login-view').hidden = false; state.identity = null; }
async function openWorkspace(initialSession) {
  const session = initialSession || await api('/api/session');
  if (!session.paired) { $('#login-view').hidden = true; $('#workspace').hidden = true; $('#pending-view').hidden = false; $('#pending-panel').textContent = session.panel || 'حورس'; $('#pending-expiry').textContent = `اشتراك الواجهة حتى ${new Date(session.expires * 1000).toLocaleDateString('ar-EG')}`; state.identity = null; return; }
  const [identity, options] = await Promise.all([rpc('session.status'), rpc('streams.options')]);
  $('#pending-view').hidden = true;
  state.identity = identity; state.options = options; $('#account-expiry').textContent = `اشتراك الواجهة حتى ${new Date(session.expires * 1000).toLocaleDateString('ar-EG')}`;
  $('#login-view').hidden = true; $('#workspace').hidden = false; $('#instance').textContent = state.identity.instance;
  $('#account-name').textContent = state.identity.name; $('#connection').textContent = '● متصل بالمين'; $('#connection').classList.add('green');
  $('#server-count').textContent = state.options.servers.filter(s => s.online && s.enabled).length;
  $('#new-stream').hidden = !capable('streams.save') || !state.identity.permissions.add_stream; $('#open-import').hidden = !capable('import.apply');
  $$('[data-bulk]').forEach(button => button.hidden = !capable('streams.control'));
  fillSelect($('#server-filter'), state.options.servers); fillSelect($('#probe-server'), state.options.servers.filter(s => s.online && s.enabled)); fillSelect($('#import-server'), state.options.servers.filter(s => s.enabled));
  fillSelect($('#import-category'), state.options.categories); fillSelect($('#import-bouquet'), state.options.bouquets);
  await load();
}
function fillSelect(select, items, selected = []) { const placeholder = [...select.options].filter(o => o.value === ''); select.replaceChildren(...placeholder); for (const item of items) { const option = element('option', item.name); option.value = item.id; option.selected = selected.map(Number).includes(Number(item.id)); select.append(option); } }
async function load() {
  if (state.loading) return; state.loading = true; $('#streams').setAttribute('aria-busy', 'true');
  try {
    const result = await rpc('streams.list', { page: state.page, limit: state.limit, q: $('#search').value, status: $('#status-filter').value, server_id: Number($('#server-filter').value) || null });
    state.items = result.items; state.page = result.page; state.selected.clear(); updateBulk();
    $('#streams').replaceChildren(...result.items.map(renderRow)); $('#empty').hidden = result.total !== 0;
    $('#total-count').textContent = result.total.toLocaleString('ar-EG'); $('#result-count').textContent = result.total;
    $('#running-count').textContent = result.items.filter(item => item.servers.some(s => Number(s.pid) > 0 && Number(s.stream_status) === 0)).length;
    $('#page-info').textContent = `صفحة ${result.page} من ${Math.max(1, Math.ceil(result.total / result.limit))} · ${result.total} قناة`;
    $('#prev').disabled = result.page <= 1; $('#next').disabled = result.page * result.limit >= result.total;
    $('#updated').textContent = `آخر تحديث ${new Date().toLocaleTimeString('ar-EG', { hour: '2-digit', minute: '2-digit' })}`;
    $('#connection').textContent = '● متصل بالمين';
  } finally { state.loading = false; $('#streams').removeAttribute('aria-busy'); }
}
function streamState(server) { if (Number(server.stream_status) === 1) return ['المصدر لا يعمل', 'error']; if (Number(server.pid) > 0 && Number(server.stream_status) === 0 && !Number(server.to_analyze)) return ['يعمل', 'green']; if (Number(server.pid) > 0 || Number(server.monitor_pid) > 0) return ['جارٍ التجهيز', 'blue']; return [Number(server.on_demand) ? 'عند الطلب' : 'متوقف', '']; }
function renderRow(item) {
  const tr = element('tr'); tr.dataset.id = item.id; const choose = element('input'); choose.type = 'checkbox'; choose.setAttribute('aria-label', `تحديد ${item.stream_display_name}`); choose.addEventListener('change', () => { choose.checked ? state.selected.add(item.id) : state.selected.delete(item.id); updateBulk(); });
  const td = element('td'); td.append(choose); tr.append(td);
  const name = element('td'), channel = element('div', undefined, 'channel'), text = element('div'); text.append(element('strong', item.stream_display_name), element('small', `#${item.id}`)); channel.append(element('span', String(item.stream_display_name).slice(0, 1), 'channel-icon'), text); name.append(channel); tr.append(name);
  const servers = element('td'); if (!item.servers.length) servers.textContent = 'غير موزّعة';
  for (const server of item.servers) { const [label, cls] = streamState(server), known = state.options.servers.find(s => s.id === Number(server.server_id)); servers.append(element('span', `${known?.name || '#' + server.server_id} · ${label}`, `server-badge ${cls}`)); }
  tr.append(servers); const actions = element('td'), group = element('div', undefined, 'row-actions');
  const buttons = [['▶', 'تشغيل', 'streams.control', () => control([item.id], 'start')], ['■', 'إيقاف', 'streams.control', () => control([item.id], 'stop')], ['◉', 'معاينة', 'streams.preview', () => preview(item)], ['✎', 'تعديل', 'streams.detail', () => edit(item.id)], ['×', 'حذف', 'streams.delete', async () => { if (confirm(`حذف القناة «${item.stream_display_name}»؟ لا يمكن التراجع عن الحذف.`)) { await rpc('streams.delete', { id: item.id, confirm: item.id }); await load(); notify('تم حذف القناة.'); } }]];
  for (const [symbol, label, op, action] of buttons) if (capable(op) && (op !== 'streams.detail' || capable('streams.save') && state.identity.permissions.edit_stream)) { const b = element('button', symbol); b.title = label; b.setAttribute('aria-label', `${label} ${item.stream_display_name}`); b.addEventListener('click', () => busy(b, action)); group.append(b); }
  actions.append(group); tr.append(actions); return tr;
}
function updateBulk() { $('#bulk').hidden = state.selected.size === 0; $('#selected-count').textContent = `${state.selected.size} قناة محددة`; $('#select-all').checked = state.items.length > 0 && state.selected.size === state.items.length; $('#select-all').indeterminate = state.selected.size > 0 && state.selected.size < state.items.length; }
async function control(ids, action) { if (action === 'stop' && !confirm(`إيقاف البث لعدد ${ids.length} قناة؟`)) return; await rpc('streams.control', { ids, action }); notify('قَبِل السيرفر الأمر. ستُحدّث حالة القنوات عند تأكيدها.'); await load(); setTimeout(() => { if (state.identity) load().catch(error => notify(human(error))); }, 2500); }
const advanced = [
  ['user_agent', 'User-Agent', 'text'], ['http_proxy', 'بروكسي المصدر', 'text'], ['cookie', 'Cookies', 'text'], ['headers', 'HTTP Headers', 'textarea'], ['force_input_acodec', 'كودك الصوت الوارد', 'text'], ['max_height', 'أقصى ارتفاع للصورة', 'number'], ['transcode_profile_id', 'ملف التحويل', 'profiles'], ['epg_id', 'دليل البرامج', 'epg'], ['channel_id', 'معرّف EPG للقناة', 'text'], ['epg_lang', 'لغة EPG', 'text'], ['epg_offset', 'فرق توقيت EPG', 'number'], ['delay_minutes', 'تأخير البث بالدقائق', 'number'], ['tv_archive_duration', 'أيام الأرشيف', 'number'], ['tv_archive_server_id', 'سيرفر الأرشيف', 'servers'], ['custom_map', 'تحديد مسارات الصوت والصورة', 'text'], ['custom_ffmpeg', 'FFmpeg مخصص', 'textarea'], ['custom_sid', 'معرّف SID مخصص', 'text'], ['fps_threshold', 'حد FPS لإعادة التشغيل', 'number'], ['probesize_ondemand', 'حجم الفحص عند الطلب', 'number'], ['llod', 'وضع Low Latency On-Demand (0–2)', 'number'], ['vframes_server_id', 'سيرفر التقاط الصور', 'servers'], ['capture_server_id', 'سيرفر الالتقاط', 'servers'], ['adaptive_link', 'قنوات Adaptive — أرقام مفصولة بفاصلة', 'ids'], ['title_sync', 'مزامنة العنوان — provider_stream', 'text'], ['external_push', 'وجهات RTMP — JSON حسب رقم السيرفر', 'textarea'], ['notes', 'ملاحظات', 'textarea'], ['days_to_restart', 'أيام إعادة التشغيل المجدولة', 'days'], ['time_to_restart', 'وقت إعادة التشغيل (بتوقيت المين)', 'time'], ['read_native', 'قراءة المصدر بالسرعة الأصلية', 'checkbox'], ['force_ffmpeg', 'فرض FFmpeg', 'checkbox'], ['gen_timestamps', 'توليد الطوابع الزمنية', 'checkbox'], ['stream_all', 'جميع مسارات المصدر', 'checkbox'], ['direct_source', 'مصدر مباشر', 'checkbox'], ['direct_proxy', 'بروكسي مباشر', 'checkbox'], ['fps_restart', 'إعادة التشغيل عند انخفاض FPS', 'checkbox'], ['allow_record', 'السماح بالتسجيل', 'checkbox'], ['rtmp_output', 'مخرج RTMP', 'checkbox'], ['skip_ffprobe', 'تجاوز فحص المصدر', 'checkbox'], ['restart_on_edit', 'تشغيل / إعادة تشغيل القناة بعد الحفظ', 'checkbox']
];
async function edit(id) {
  const data = id ? await rpc('streams.detail', { id }) : { stream_source: [], servers: [], category_id: [], bouquets: [], on_demand: [], probesize_ondemand: 128000, fps_threshold: 90, time_to_restart: '06:00' };
  const form = $('#stream-form'); form.reset(); form.elements.id.value = id || ''; $('#form-error').textContent = ''; $('#probe-result').textContent = '';
  form.elements.stream_display_name.value = data.stream_display_name || ''; form.elements.stream_icon.value = data.stream_icon || ''; $('#sources').value = data.stream_source.join('\n');
  fillSelect(form.elements.category_id, state.options.categories, data.category_id); fillSelect(form.elements.bouquets, state.options.bouquets, data.bouquets);
  $('#server-assignments').replaceChildren();
  for (const server of state.options.servers) {
    const row = element('div', undefined, 'assignment'), label = element('label'), check = element('input'); check.type = 'checkbox'; check.dataset.server = server.id; check.checked = data.servers.some(s => s.id === server.id); label.append(check, document.createTextNode(server.name + (server.online ? '' : ' · غير متصل')));
    const parent = element('select'); parent.dataset.parent = server.id; parent.setAttribute('aria-label', `المصدر الأب لـ ${server.name}`); const origin = element('option', 'المصدر الأصلي'); origin.value = '0'; parent.append(origin); fillSelect(parent, [{ id: 0, name: 'المصدر الأصلي' }, ...state.options.servers.filter(s => s.id !== server.id)], [data.servers.find(s => s.id === server.id)?.parent || 0]);
    const od = element('label', undefined, 'check-label'), odCheck = element('input'); odCheck.type = 'checkbox'; odCheck.dataset.demand = server.id; odCheck.checked = data.on_demand.includes(server.id); od.append(odCheck, document.createTextNode('عند الطلب')); row.append(label, parent, od); $('#server-assignments').append(row);
  }
  $('#advanced').replaceChildren();
  for (const [key, title, type] of advanced) {
    if (['custom_map', 'custom_ffmpeg'].includes(key) && !state.identity.full_admin) continue;
    const label = element('label', title); let input;
    if (key === 'external_push') { input = element('input'); input.type = 'hidden'; input.value = data[key] || ''; const holder = element('div'), add = element('button', '＋ إضافة وجهة RTMP', 'secondary'); add.type = 'button'; const rows = element('div'); const push = (sid, url) => { const row = element('div', undefined, 'push-row'), server = element('select'), target = element('input'), remove = element('button', '×', 'quiet'); remove.type = 'button'; remove.setAttribute('aria-label', 'حذف الوجهة'); server.setAttribute('aria-label', 'سيرفر الإرسال'); fillSelect(server, state.options.servers, [sid]); target.dir = 'ltr'; target.placeholder = 'rtmp://…'; target.value = url; target.maxLength = 4096; target.setAttribute('aria-label', 'رابط RTMP'); const sync = () => { const targets = {}; for (const item of $$('.push-row', rows)) { const selected = $('select', item).value, value = $('input', item).value.trim(); if (value) (targets[selected] ||= []).push(value); } input.value = JSON.stringify(targets); }; remove.addEventListener('click', () => { row.remove(); sync(); }); server.addEventListener('change', sync); target.addEventListener('input', sync); row.append(server, target, remove); rows.append(row); }; try { for (const [sid, urls] of Object.entries(JSON.parse(data[key] || '{}'))) for (const url of urls) push(Number(sid), url); } catch {} add.addEventListener('click', () => push(state.options.servers[0]?.id, '')); holder.append(rows, add); label.append(holder); }
    else if (type === 'days') { input = element('select'); input.multiple = true; for (const [day, title] of [['Monday', 'الإثنين'], ['Tuesday', 'الثلاثاء'], ['Wednesday', 'الأربعاء'], ['Thursday', 'الخميس'], ['Friday', 'الجمعة'], ['Saturday', 'السبت'], ['Sunday', 'الأحد']]) { const option = element('option', title); option.value = day; option.selected = (data[key] || []).includes(day); input.append(option); } }
    else if (['profiles', 'epg', 'servers'].includes(type)) { input = element('select'); fillSelect(input, [{ id: 0, name: 'بدون' }, ...state.options[type]], [data[key] || 0]); }
    else { input = element(type === 'textarea' ? 'textarea' : 'input'); if (type !== 'textarea') input.type = type === 'ids' ? 'text' : type; if (type === 'checkbox') { input.checked = !!Number(data[key]); label.className = 'check-label'; } else { input.value = type === 'ids' ? (data[key] || []).join(', ') : data[key] ?? ''; input.dir = 'ltr'; if (type === 'number') { input.min = ['epg_offset'].includes(key) ? '-168' : '0'; input.max = key === 'probesize_ondemand' ? '100000000' : key === 'llod' ? '2' : '100000'; } else input.maxLength = key === 'external_push' ? 16384 : 8192; } }
    input.name = key; input.dataset.field = type; label.append(input); $('#advanced').append(label);
  }
  $('#editor-title').textContent = id ? `تعديل قناة #${id}` : 'إضافة قناة'; $('#editor').showModal();
}
function editorFields() {
  const form = $('#stream-form'), fields = { stream_display_name: form.elements.stream_display_name.value.trim(), stream_icon: form.elements.stream_icon.value.trim(), stream_source: $('#sources').value.split(/\r?\n/).map(s => s.trim()).filter(Boolean), category_id: [...form.elements.category_id.selectedOptions].map(o => Number(o.value)), bouquets: [...form.elements.bouquets.selectedOptions].map(o => Number(o.value)), servers: $$('[data-server]:checked', form).map(e => ({ id: Number(e.dataset.server), parent: Number($(`[data-parent="${e.dataset.server}"]`, form).value) })), on_demand: $$('[data-demand]:checked', form).filter(e => $(`[data-server="${e.dataset.demand}"]`, form).checked).map(e => Number(e.dataset.demand)) };
  for (const input of $$('[data-field]', form)) fields[input.name] = input.type === 'checkbox' ? input.checked : input.dataset.field === 'days' ? [...input.selectedOptions].map(o => o.value) : input.dataset.field === 'ids' ? input.value.split(/[,،\s]+/).filter(Boolean).map(Number) : input.dataset.field === 'number' || input.tagName === 'SELECT' ? Number(input.value) : input.value;
  return fields;
}
async function catalogSearch(append = false) {
  const result = await rpc('catalog.search', { q: $('#catalog-query').value, page: state.catalogPage }); if (!append) $('#catalog-results').replaceChildren();
  if (!result.items.length) $('#catalog-results').append(element('p', result.status?.ready ? 'لا توجد نتائج.' : 'الدليل غير جاهز. اضغط تحديث الدليل.', 'muted'));
  for (const item of result.items) { const row = element('div', undefined, 'catalog-row'), label = element('span', item.name), button = element('button', 'عرض المصادر', 'secondary'); label.append(element('small', item.id)); button.addEventListener('click', () => busy(button, async () => { const detail = await rpc('catalog.channel', { channel_id: item.id }); row.replaceChildren(label); for (const source of detail.sources) { const b = element('button', source.quality || source.title || 'اختيار المصدر', 'secondary'); b.addEventListener('click', () => { const form = $('#stream-form'); if (!form.elements.stream_display_name.value) form.elements.stream_display_name.value = item.name; $('#sources').value = [$('#sources').value, source.url].filter(Boolean).join('\n'); if (source.user_agent) form.elements.user_agent.value = source.user_agent; if (source.referrer) form.elements.headers.value = `Referer: ${source.referrer}`; $('#catalog').close(); $('#sources').focus(); }); row.append(b); } })); row.append(label, button); $('#catalog-results').append(row); }
  $('#catalog-next').hidden = !result.more;
}
async function preview(item) {
  clearTimeout(state.previewTimer); $('#player-title').textContent = item.stream_display_name; $('#player-status').textContent = 'جارٍ تجهيز المعاينة…'; $('#player-video').replaceChildren(); $('#player').showModal();
  const started = Date.now();
  const tick = async () => {
    if (!$('#player').open) return;
    try { const result = await rpc('streams.preview', { id: item.id });
      const states = { preparing: 'القناة قيد التجهيز…', stopped: 'القناة متوقفة. شغّلها من القائمة أولًا.', unassigned: 'القناة غير موزّعة على سيرفر.', source_failed: 'تعذر تشغيل المصدر.', proxy_unavailable: 'بروكسي HTTPS غير متاح.', agent_update_required: 'يحتاج وكيل اللود إلى تحديث.' };
      if (result.state !== 'ready') { $('#player-status').textContent = states[result.state] || result.state; if (result.state === 'preparing' && Date.now() - started < 45000) state.previewTimer = setTimeout(tick, 2000); return; }
      const warm = await fetch(result.url, { cache: 'no-store', credentials: 'omit' });
      if (!warm.ok) { if ([404, 425, 503].includes(warm.status) && Date.now() - started < 45000) { $('#player-status').textContent = 'جارٍ تجهيز مقاطع البث…'; state.previewTimer = setTimeout(tick, 2000); return; } throw new Error('PREVIEW_UNAVAILABLE'); }
      if (!$('#player').open) return; $('#player-status').textContent = result.proxied ? 'المعاينة عبر البروكسي' : 'المعاينة عبر سيرفر البث';
      const video = element('video'); video.controls = true; video.playsInline = true; video.muted = true; video.className = 'video-js'; $('#player-video').replaceChildren(video);
      if (video.canPlayType('application/vnd.apple.mpegurl')) { video.src = result.url; video.play().catch(() => {}); }
      else { await videoLibrary(); if (!$('#player').open) return; state.player = window.videojs(video, { controls: true, autoplay: true, responsive: true, sources: [{ src: result.url, type: result.mime }] }); state.player.on('error', () => { $('#player-status').textContent = 'تعذرت المعاينة. راجع شهادة HTTPS واتصال سيرفر البث.'; }); }
    } catch (error) { $('#player-status').textContent = human(error); }
  }; await tick();
}
let videoPromise;
function videoLibrary() { return videoPromise ||= new Promise((resolve, reject) => { const css = element('link'); css.rel = 'stylesheet'; css.href = basePath + '/assets/video-js.min.css'; document.head.append(css); const js = element('script'); js.src = basePath + '/assets/video.min.js'; js.onload = resolve; js.onerror = () => reject(new Error('PLAYER_LOAD_FAILED')); document.head.append(js); }); }
$('#login-form').addEventListener('submit', e => { e.preventDefault(); $('#login-error').textContent = ''; busy($('button', e.target), async () => { const result = await api('/api/login', { username: e.target.elements.username.value, password: e.target.elements.password.value }); e.target.elements.password.value = ''; state.csrf = result.csrf; await openWorkspace(); }, $('#login-error')); });
$('#logout').addEventListener('click', () => busy($('#logout'), async () => { await api('/api/logout', {}); showLogin(); await boot(); }));
$('#pending-logout').addEventListener('click', e => busy(e.currentTarget, async () => { await api('/api/logout', {}); showLogin(); await boot(); }));
$('#refresh').addEventListener('click', e => busy(e.currentTarget, load));
$('#filters').addEventListener('submit', e => { e.preventDefault(); state.page = 1; load().catch(error => notify(human(error))); });
$('#prev').addEventListener('click', () => { state.page--; load().catch(error => notify(human(error))); }); $('#next').addEventListener('click', () => { state.page++; load().catch(error => notify(human(error))); });
$('#page-size').addEventListener('change', e => { state.limit = Number(e.target.value); state.page = 1; load().catch(error => notify(human(error))); });
$('#select-all').addEventListener('change', e => { state.selected = new Set(e.target.checked ? state.items.map(i => i.id) : []); $$('#streams input[type=checkbox]').forEach(c => c.checked = e.target.checked); updateBulk(); });
$('#clear-selection').addEventListener('click', () => { state.selected.clear(); $$('#streams input[type=checkbox]').forEach(c => c.checked = false); updateBulk(); });
$$('[data-bulk]').forEach(b => b.addEventListener('click', () => busy(b, () => control([...state.selected], b.dataset.bulk))));
$('#new-stream').addEventListener('click', e => busy(e.currentTarget, () => edit()));
$$('[data-close]').forEach(b => b.addEventListener('click', () => b.closest('dialog').close()));
$('#stream-form').addEventListener('submit', e => { e.preventDefault(); $('#form-error').textContent = ''; busy($('button[type=submit]', e.target), async () => { const id = Number(e.target.elements.id.value) || null; await rpc('streams.save', { id, fields: editorFields() }); $('#editor').close(); await load(); notify('تم حفظ القناة على المين.'); }, $('#form-error')); });
$('#probe').addEventListener('click', e => busy(e.currentTarget, async () => { $('#probe-result').textContent = 'جارٍ الفحص…'; const form = $('#stream-form'); const result = await rpc('sources.probe', { server_id: Number($('#probe-server').value), url: $('#sources').value.split(/\r?\n/)[0].trim(), user_agent: form.elements.user_agent.value, http_proxy: form.elements.http_proxy.value, cookie: form.elements.cookie.value, headers: form.elements.headers.value }); $('#probe-result').textContent = result.media.map(m => `${m.codec_type}: ${m.codec_name}${m.width ? ` ${m.width}×${m.height}` : ''}`).join(' · '); }, $('#probe-result')));
$('#catalog-open').addEventListener('click', () => { $('#catalog').showModal(); });
$('#catalog-form').addEventListener('submit', e => { e.preventDefault(); state.catalogPage = 1; busy($('button', e.target), () => catalogSearch()); });
$('#catalog-next').addEventListener('click', e => { state.catalogPage++; busy(e.currentTarget, () => catalogSearch(true)); });
$('#catalog-refresh').addEventListener('click', e => busy(e.currentTarget, async () => { await rpc('catalog.refresh'); $('#catalog-results').replaceChildren(element('p', 'طُلب تحديث الدليل في الخلفية. أعد البحث بعد قليل.', 'muted')); }));
let importItems = [];
$('#open-import').addEventListener('click', () => { $('#importer').showModal(); });
$('#m3u-file').addEventListener('change', async e => { const file = e.target.files[0]; if (!file) return; if (file.size > 524288) { $('#import-result').textContent = 'حجم الملف يتجاوز 512KB.'; return; } $('#m3u-text').value = await file.text(); $('#import-apply').disabled = true; });
$('#m3u-text').addEventListener('input', () => $('#import-apply').disabled = true);
$('#import-review').addEventListener('click', e => busy(e.currentTarget, async () => { const result = await rpc('import.review', { text: $('#m3u-text').value }); importItems = result.items; $('#import-result').textContent = `${result.count} قناة للمراجعة.`; $('#import-rows').replaceChildren(...result.items.map((item, index) => { const row = element('div', undefined, 'import-row'), label = element('label'), check = element('input'); check.type = 'checkbox'; check.checked = true; check.dataset.import = index; label.append(check, document.createTextNode(item.name || 'بدون اسم')); row.append(label); return row; })); $('#import-apply').disabled = !result.count; }, $('#import-result')));
$('#import-apply').addEventListener('click', e => busy(e.currentTarget, async () => { const items = $$('[data-import]:checked').map(c => importItems[Number(c.dataset.import)]); if (!items.length) return; const sid = Number($('#import-server').value); if (!confirm(`إضافة ${items.length} قناة جديدة بدون تشغيل؟`)) return; const result = await rpc('import.apply', { items, fields: { servers: sid ? [{ id: sid, parent: 0 }] : [], category_id: $('#import-category').value ? [Number($('#import-category').value)] : [], bouquets: $('#import-bouquet').value ? [Number($('#import-bouquet').value)] : [] } }); const added = result.items.filter(i => i.ok).length; $('#import-result').textContent = `تمت إضافة ${added} من ${items.length}.` + result.items.filter(i => !i.ok).map(i => ` السطر ${i.row + 1}: ${i.error}`).join(''); $('#import-rows').replaceChildren(); importItems = []; await load(); }, $('#import-result')));
$('#player').addEventListener('close', () => { clearTimeout(state.previewTimer); if (state.player) { state.player.dispose(); state.player = null; } $('#player-video').replaceChildren(); });
const mobileMenu = matchMedia('(max-width:700px)');
function setMenu(open) { document.body.classList.toggle('menu-open', open); $('#menu-toggle').setAttribute('aria-expanded', String(open)); $('aside').inert = mobileMenu.matches && !open; if (mobileMenu.matches && !open) $('aside').setAttribute('aria-hidden', 'true'); else $('aside').removeAttribute('aria-hidden'); }
mobileMenu.addEventListener('change', () => setMenu(false));setMenu(false);
$('#menu-toggle').addEventListener('click', () => { const open = !document.body.classList.contains('menu-open'); setMenu(open); if (open) $('aside a').focus(); });
document.addEventListener('click', e => { if (document.body.classList.contains('menu-open') && !e.target.closest('aside') && !e.target.closest('#menu-toggle')) setMenu(false); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && document.body.classList.contains('menu-open')) { setMenu(false); $('#menu-toggle').focus(); } });
setInterval(() => { if (state.identity && !document.hidden && !$('dialog[open]') && !state.selected.size) load().catch(() => { $('#connection').textContent = 'تعذر تحديث الحالة'; }); }, 20000);
async function boot() { try { const session = await api('/api/session'); state.csrf = session.csrf; if (session.authenticated) await openWorkspace(session); else showLogin(); } catch (error) { showLogin(); $('#login-error').textContent = human(error); } finally { $('#boot-loader').hidden = true; } }
boot();
