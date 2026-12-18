import { RULE_LABELS, compareTexts, exerciseFor, nnOriginal, splitSentences, validStory } from './trainer-core.js?v=20261124-5';
import { demoStory } from './demo-story.js?v=20261123';

const $ = id => document.getElementById(id);
const STORAGE_KEY = 'between-lines.practice.v1';
const COMPLETED_KEY = 'count_hit';
const modeHints = {
  syntax: 'Верните знаки препинания и восстановите НН. Дефисы убраны из задания и не учитываются при сравнении. Точки, вопросительные и восклицательные знаки сохранены.',
  dictation: 'Слушайте историю по предложениям и записывайте её. Чтение можно приостановить и повторить.',
  nn: 'Восстановите НН там, где это необходимо. Пунктуация сохранена; слова с одной Н менять не нужно.',
};
let story = null, mode = 'syntax', answers = {}, csrf = '', busy = false, completing = false, completedCount = 0;
let requestController = null, phraseIndex = 0, speechState = 'idle', speechRun = 0;
const synth = window.speechSynthesis;

function status(message, error = false) {
  $('status').textContent = message;
  $('status').dataset.tone = error ? 'error' : 'info';
}
function renderCompletedCount() {
  $('dictation-count-value').textContent = completedCount.toLocaleString('ru-RU');
}
function restoreCompletedCount() {
  try {
    const saved = Number(localStorage.getItem(COMPLETED_KEY));
    completedCount = Number.isSafeInteger(saved) && saved >= 0 ? saved : 0;
  } catch { completedCount = 0; }
  renderCompletedCount();
}
function incrementCompletedCount() {
  completedCount++;
  try { localStorage.setItem(COMPLETED_KEY, String(completedCount)); }
  catch { $('progress-note').textContent = 'Счётчик сохраняется только до перезагрузки страницы.'; }
  renderCompletedCount();
}
function save() {
  if (!story) return;
  answers[mode] = $('mytxt').value;
  try { localStorage.setItem(STORAGE_KEY, JSON.stringify({ story, mode, answers })); }
  catch { $('progress-note').textContent = 'Автосохранение недоступно в этом браузере.'; }
}
function updateCount() {
  $('char-count').textContent = `${Array.from($('mytxt').value).length.toLocaleString('ru-RU')} знаков`;
}
function controls() {
  const locked = busy || completing;
  $('generate').disabled = locked;
  $('generate').classList.toggle('is-loading', busy);
  $('generate').textContent = busy ? 'Загружаем историю…' : 'Получить историю';
  $('demo').disabled = locked;
  for (const id of ['mytxt', 'compare', 'reset']) $(id).disabled = !story || locked;
  document.querySelectorAll('#keyboard button').forEach(button => { button.disabled = !story || locked; });
  document.querySelectorAll('#mode-tabs button').forEach(button => { button.disabled = locked; });
  $('editor-area').setAttribute('aria-busy', String(locked));
}
function stopSpeech() {
  speechRun++;
  synth?.cancel();
  speechState = 'idle';
  $('audio-play').textContent = 'Слушать';
  $('audio-play').setAttribute('aria-label', 'Слушать предложение');
}
function audioPosition() {
  const phrases = story ? splitSentences(story.text) : [];
  $('audio-position').textContent = phrases.length ? `${phraseIndex + 1} / ${phrases.length}` : '0 / 0';
  $('audio-prev').disabled = phraseIndex === 0;
  $('audio-next').disabled = phraseIndex >= phrases.length - 1;
  $('audio-play').disabled = !synth || !phrases.length;
}
function hideResults() {
  $('results').hidden = true;
  for (const id of ['diff-output', 'original-text', 'rule-examples']) $(id).replaceChildren();
  $('original-details').open = false;
}
function showMode() {
  stopSpeech();
  hideResults();
  $('mode-hint').textContent = modeHints[mode];
  $('editor-area').setAttribute('aria-labelledby', `mode-${mode}`);
  document.querySelectorAll('#mode-tabs button').forEach(button => {
    const selected = button.dataset.mode === mode;
    button.setAttribute('aria-selected', String(selected));
    button.tabIndex = selected ? 0 : -1;
  });
  $('audio-controls').hidden = !story || mode !== 'dictation';
  $('mytxt').value = story ? (answers[mode] ?? exerciseFor(story, mode)) : '';
  $('mytxt').placeholder = mode === 'dictation' ? 'Здесь начинается ваш диктант…' : 'Получите историю или откройте пример, чтобы начать.';
  $('audio-note').textContent = synth ? 'По одному предложению. Повторяйте столько раз, сколько нужно.' : 'Озвучивание не поддерживается браузером. Выберите другой режим.';
  audioPosition();
  controls();
  updateCount();
}
function setStory(nextStory, restored = false) {
  story = nextStory;
  if (!restored) answers = {};
  phraseIndex = 0;
  $('genre').textContent = story.genre;
  const sourceLabel = story.source === 'demo' ? 'Демонстрационный текст · не из очереди'
    : story.source === 'queue' ? 'Оригинальный ИИ-текст из очереди' : 'Оригинальный ИИ-текст';
  $('story-meta').textContent = `${sourceLabel} · ${Array.from(story.text).length.toLocaleString('ru-RU')} знаков`;
  $('generation-note').textContent = story.source === 'demo'
    ? 'Это специально написанный пример, не отрывок из книги и не история из очереди. Новые ИИ-истории подготовлены заранее.'
    : story.source === 'queue'
      ? 'Загруженная история зарезервирована на 24 часа до проверки. Черновик остаётся в этом браузере. Разбор подготовлен ИИ и может содержать неточности.'
      : 'Черновик остаётся в этом браузере. Разбор подготовлен ИИ и может содержать неточности.';
  $('progress-note').textContent = restored ? 'Восстановлено из этого браузера.' : 'Черновик сохраняется в этом браузере.';
  document.body.classList.add('has-story');
  showMode();
  save();
}
function confirmReplace(reset = false) {
  if (!story) return Promise.resolve(true);
  const dialog = $('confirm-replace');
  $('confirm-title').textContent = reset ? 'Начать этот режим заново?' : 'Заменить текущую историю?';
  $('confirm-description').textContent = reset
    ? 'Правки в текущем режиме будут сброшены. Черновики в других режимах сохранятся.'
    : 'После успешной загрузки новой истории черновики всех режимов будут заменены. Непроверенная история останется зарезервированной на 24 часа. Если загрузка не удастся, текущий текст сохранится.';
  $('confirm-accept').textContent = reset ? 'Начать заново' : 'Заменить историю';
  return new Promise(resolve => {
    dialog.returnValue = 'cancel';
    dialog.addEventListener('close', () => resolve(dialog.returnValue === 'accept'), { once: true });
    dialog.showModal();
  });
}
$('confirm-accept').addEventListener('click', () => $('confirm-replace').close('accept'));
$('confirm-cancel').addEventListener('click', () => $('confirm-replace').close('cancel'));

function queueStatus(available = null) {
  const ready = Number.isInteger(available) && available >= 0;
  $('connection-status').textContent = ready ? `В очереди: ${available.toLocaleString('ru-RU')}` : 'База недоступна';
  $('setup').hidden = ready;
}
async function connection() {
  try {
    const response = await fetch('api.php', { headers: { Accept: 'application/json' }, cache: 'no-store', signal: AbortSignal.timeout(10000) });
    const data = await response.json();
    if (typeof data.csrf === 'string') csrf = data.csrf;
    if (!response.ok || data.ready !== true || !csrf || !Number.isInteger(data.available) || data.available < 0) throw new Error('База недоступна');
    queueStatus(data.available);
    return true;
  } catch {
    queueStatus();
    return false;
  }
}
$('generate').addEventListener('click', async () => {
  if (busy || !(await confirmReplace())) return;
  save();
  stopSpeech();
  busy = true;
  controls();
  status('Загружаем готовую историю из очереди…');
  requestController = new AbortController();
  const timeout = setTimeout(() => requestController?.abort(), 15000);
  try {
    if (!csrf) await connection();
    if (!csrf) throw new Error('Нет связи с PHP-сервером. Откройте сайт через веб-сервер, а не как файл.');
    const response = await fetch('api.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ action: 'take' }), signal: requestController.signal,
    });
    if (response.status === 403) {
      csrf = '';
      throw new Error('Сессия истекла. Попробуйте получить историю ещё раз. Текущий черновик сохранён.');
    }
    if (response.status === 503) { queueStatus(); $('setup').open = true; }
    let data;
    try { data = await response.json(); }
    catch { queueStatus(); throw new Error('Сервер вернул некорректный ответ. Проверьте PHP и повторите попытку.'); }
    if (!response.ok) {
      if (data.code === 'queue_empty') {
        queueStatus(0);
        throw new Error('Очередь пока пуста. Попробуйте позже или откройте пример.');
      }
      queueStatus();
      if (data.code === 'database_unavailable') $('setup').open = true;
      throw new Error(data.error || 'Не удалось получить историю. Попробуйте ещё раз.');
    }
    queueStatus(data.available);
    if (!validStory(data.story)) throw new Error('Текст не прошёл проверку формата. Попробуйте ещё раз.');
    setStory(data.story);
    status('История загружена. Восстановите текст, затем откройте проверку.');
  } catch (error) {
    if (error.name === 'AbortError' || error instanceof TypeError) queueStatus();
    status(error.name === 'AbortError' ? 'Сервер не успел ответить. Прежний текст сохранён; попробуйте позже.' : error.message, true);
  } finally {
    clearTimeout(timeout);
    requestController = null;
    busy = false;
    controls();
  }
});
$('demo').addEventListener('click', async () => {
  if (busy || !(await confirmReplace())) return;
  setStory(demoStory);
  status('Открыт демонстрационный текст, не из очереди. Новые ИИ-истории подготовлены заранее — нажмите «Получить историю».');
});
$('mode-tabs').addEventListener('click', event => {
  const button = event.target.closest('button[data-mode]');
  if (!button || button.hidden || busy || button.dataset.mode === mode) return;
  save();
  mode = button.dataset.mode;
  showMode();
  save();
});
$('mode-tabs').addEventListener('keydown', event => {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  const tabs = [...$('mode-tabs').querySelectorAll('button')].filter(button => !button.hidden);
  let index = tabs.indexOf(document.activeElement);
  if (event.key === 'Home') index = 0;
  else if (event.key === 'End') index = tabs.length - 1;
  else index = (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
  tabs[index].focus();
  tabs[index].click();
});
$('mytxt').addEventListener('input', () => { hideResults(); updateCount(); save(); });
$('keyboard').addEventListener('mousedown', event => { if (event.target.closest('button')) event.preventDefault(); });
$('keyboard').addEventListener('click', event => {
  const button = event.target.closest('button'), input = $('mytxt');
  if (!button || input.disabled) return;
  let start = input.selectionStart, end = input.selectionEnd;
  input.focus();
  if (button.dataset.edit === 'left' || button.dataset.edit === 'right') {
    const position = button.dataset.edit === 'left' ? Math.max(0, start - 1) : Math.min(input.value.length, end + 1);
    input.setSelectionRange(position, position);
    return;
  }
  const value = button.dataset.insert ?? '';
  if (button.dataset.edit === 'backspace' && start === end) start = Math.max(0, start - 1);
  if (button.dataset.edit === 'delete' && start === end) end = Math.min(input.value.length, end + 1);
  if (input.value.length - (end - start) + value.length > input.maxLength) return;
  input.setRangeText(value, start, end, 'end');
  input.dispatchEvent(new Event('input', { bubbles: true }));
});
$('reset').addEventListener('click', async () => {
  if (!story || !(await confirmReplace(true))) return;
  answers[mode] = exerciseFor(story, mode);
  showMode();
  save();
  status('Текущий режим начат заново. Черновики в других режимах сохранены.');
});
$('compare').addEventListener('click', async () => {
  if (!story || busy || completing) return;
  const checkedStory = story;
  const answer = $('mytxt').value;
  if (!answer.trim()) { status('Сначала напишите текст, который хотите проверить.', true); $('mytxt').focus(); return; }
  const original = mode === 'nn' ? nnOriginal(story) : story.text;
  let comparison;
  try { comparison = compareTexts(original, answer, mode === 'syntax'); }
  catch (error) { status(error.message, true); return; }
  incrementCompletedCount();
  $('diff-output').replaceChildren(...comparison.parts.map(part => {
    const displayType = part.type === 'delete' ? 'insert' : 'delete';
    const element = document.createElement(part.type === 'equal' ? 'span' : displayType === 'insert' ? 'ins' : 'del');
    element.textContent = part.text;
    if (part.type !== 'equal') {
      element.className = `diff-${displayType}`;
      element.title = part.type === 'delete' ? 'В оригинале — восстановите этот фрагмент' : 'В вашем ответе — отличается от оригинала';
    }
    return element;
  }));
  $('result-summary').textContent = comparison.identical ? 'Отлично! Текст совпадает с оригиналом.' : `Есть отличия от оригинала: ${comparison.differences || 1}`;
  $('original-text').textContent = original;
  $('rule-examples').replaceChildren();
  for (const [key, label] of Object.entries(RULE_LABELS)) {
    if (mode === 'nn' && key !== 'nn') continue;
    const items = story.rules[key] ?? [];
    if (!items.length) continue;
    const section = document.createElement('details'), summary = document.createElement('summary');
    summary.textContent = `${label} · ${items.length}`;
    section.append(summary);
    for (const example of items) {
      const quote = document.createElement('blockquote'), explanation = document.createElement('p');
      quote.textContent = example.quote;
      explanation.textContent = example.explanation;
      section.append(quote, explanation);
    }
    $('rule-examples').append(section);
  }
  $('results').hidden = false;
  $('results').scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' });
  status('Проверка готова. Отличие от оригинала не всегда означает ошибку: возможна авторская пунктуация.');
  save();

  if (checkedStory.source !== 'queue' || !Number.isSafeInteger(checkedStory.queue_id) || checkedStory.queue_id <= 0
    || typeof checkedStory.queue_token !== 'string' || !/^[0-9a-f]{64}$/.test(checkedStory.queue_token)) return;
  completing = true;
  $('compare').textContent = 'Завершаем…';
  controls();
  try {
    if (!csrf && !(await connection())) throw new Error('Нет связи с PHP-сервером.');
    const response = await fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify({ action: 'complete', id: checkedStory.queue_id, token: checkedStory.queue_token }),
      signal: AbortSignal.timeout(10000),
    });
    let data;
    try { data = await response.json(); }
    catch { throw new Error('Сервер вернул некорректный ответ.'); }
    if (response.status === 403) {
      csrf = '';
      throw new Error('Сессия истекла. Повторите проверку, чтобы завершить историю.');
    }
    if (response.status === 409) {
      delete checkedStory.queue_id;
      delete checkedStory.queue_token;
      save();
      $('generation-note').textContent = 'Резервирование истекло. Локальный разбор сохранён, но история снова доступна из очереди.';
      status('Проверка готова. Резервирование истекло, поэтому удалить историю из очереди не удалось.', true);
      return;
    }
    if (!response.ok || !data || !['removed', 'missing'].includes(data.status)) {
      throw new Error(data?.error || 'Сервер не подтвердил завершение истории.');
    }
    if (Number.isInteger(data.available) && data.available >= 0) queueStatus(data.available);
    delete checkedStory.queue_id;
    delete checkedStory.queue_token;
    $('generation-note').textContent = data.status === 'missing'
      ? 'История уже была удалена из очереди. Черновик и разбор остаются в этом браузере.'
      : 'История проверена и удалена из очереди. Черновик и разбор остаются в этом браузере.';
    save();
    status(data.status === 'missing' ? 'Проверка готова. История уже была удалена из очереди.' : 'Проверка готова. История удалена из очереди.');
  } catch (error) {
    $('progress-note').textContent = 'Завершение истории не подтверждено сервером. Токен сохранён в черновике.';
    status('Проверка готова. Локальный разбор сохранён, но сервер не подтвердил удаление истории. Повторите проверку, когда появится связь.', true);
  } finally {
    completing = false;
    $('compare').textContent = 'Проверить текст';
    controls();
  }
});
$('audio-play').addEventListener('click', () => {
  if (!synth || !story) return;
  if (speechState === 'speaking') {
    synth.pause(); speechState = 'paused'; $('audio-play').textContent = 'Продолжить';
    $('audio-play').setAttribute('aria-label', 'Продолжить чтение'); return;
  }
  if (speechState === 'paused') {
    synth.resume(); speechState = 'speaking'; $('audio-play').textContent = 'Пауза';
    $('audio-play').setAttribute('aria-label', 'Приостановить чтение'); return;
  }
  stopSpeech();
  const run = speechRun;
  const utterance = new SpeechSynthesisUtterance(splitSentences(story.text)[phraseIndex]);
  utterance.lang = 'ru-RU';
  const voice = synth.getVoices().find(item => item.lang.toLowerCase().startsWith('ru'));
  if (voice) utterance.voice = voice;
  utterance.rate = Number($('audio-rate').value);
  utterance.onend = () => {
    if (run !== speechRun) return;
    speechState = 'idle'; $('audio-play').textContent = 'Повторить';
    $('audio-play').setAttribute('aria-label', 'Повторить предложение');
  };
  utterance.onerror = event => {
    if (run !== speechRun || ['canceled', 'interrupted'].includes(event.error)) return;
    stopSpeech();
    $('audio-note').textContent = 'Не удалось озвучить текст. Проверьте наличие русского голоса в браузере или системе.';
  };
  speechState = 'speaking'; $('audio-play').textContent = 'Пауза';
  $('audio-play').setAttribute('aria-label', 'Приостановить чтение');
  synth.speak(utterance);
});
for (const [id, direction] of [['audio-prev', -1], ['audio-next', 1]]) {
  $(id).addEventListener('click', () => {
    stopSpeech();
    phraseIndex = Math.max(0, Math.min(splitSentences(story.text).length - 1, phraseIndex + direction));
    audioPosition();
  });
}
$('audio-rate').addEventListener('change', stopSpeech);
window.addEventListener('pagehide', () => { save(); stopSpeech(); requestController?.abort(); });
restoreCompletedCount();
try {
  const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');
  if (validStory(saved?.story) && Object.hasOwn(modeHints, saved.mode)) {
    mode = saved.mode === 'dictation' ? 'syntax' : saved.mode;
    answers = Object.fromEntries(Object.entries(saved.answers || {}).filter(([key, value]) => Object.hasOwn(modeHints, key) && typeof value === 'string' && value.length <= 10000));
    setStory(saved.story, true);
  }
} catch { status('Сохранённый черновик недоступен. Можно начать новую историю.'); }
if (!story) showMode();
connection();
