export const RULE_LABELS = {
  direct_speech: 'Прямая речь',
  subordinate: 'Сложноподчинённые предложения',
  coordinate: 'Сложносочинённые предложения',
  nn: 'Н и НН',
};

export function normalizeText(text) {
  return text.normalize('NFC').replace(/[«»“”„]/gu, '"').replace(/[‐‑‒—–\u00AD]/gu, '-').replace(/\s+/gu, ' ').trim();
}

export function makeExercise(text) {
  return text.replace(/[,:;«»“”„"()‐‑‒—–\u00AD-]/gu, '').replace(/НН/gu, 'Н').replace(/нн/gu, 'н').replace(/[ \t]{2,}/gu, ' ').replace(/^ +| +$/gmu, '');
}

export function splitSentences(text) {
  return [...new Intl.Segmenter('ru', { granularity: 'sentence' }).segment(text)]
    .map(({ segment }) => segment.trim()).filter(Boolean);
}

export function nnOriginal(story) {
  const items = story.rules.nn ?? [];
  if (!items.length) return story.text;
  const words = items.map(({ quote }) => quote.toLocaleLowerCase('ru'));
  return splitSentences(story.text).filter(sentence => {
    const tokens = sentence.toLocaleLowerCase('ru').match(/[а-яё]+/gu) || [];
    return words.some(word => tokens.includes(word));
  }).join('\n\n');
}

export function exerciseFor(story, mode) {
  if (mode === 'dictation') return '';
  if (mode === 'nn') return nnOriginal(story).replace(/НН/gu, 'Н').replace(/нн/gu, 'н');
  return makeExercise(story.text);
}

export function compareTexts(original, answer, ignoreHyphens = false) {
  const normalize = text => {
    const value = normalizeText(text);
    return ignoreHyphens ? value.replace(/-/gu, '').replace(/\s+/gu, ' ').trim() : value;
  };
  const tokenize = text => normalize(text).match(/[\p{L}\p{N}]+|\s+|[^\p{L}\p{N}\s]/gu) || [];
  const before = tokenize(original);
  const after = tokenize(answer);
  if (before.length * after.length > 6000000) throw new Error('Слишком большой текст для сравнения. Уберите лишние фрагменты.');
  const width = after.length + 1;
  const table = new Uint16Array((before.length + 1) * width);
  for (let i = before.length - 1; i >= 0; i--) {
    for (let j = after.length - 1; j >= 0; j--) {
      table[i * width + j] = before[i] === after[j]
        ? table[(i + 1) * width + j + 1] + 1
        : Math.max(table[(i + 1) * width + j], table[i * width + j + 1]);
    }
  }
  const parts = [];
  function append(type, text) {
    if (parts.at(-1)?.type === type) parts.at(-1).text += text;
    else parts.push({ type, text });
  }
  let i = 0;
  let j = 0;
  while (i < before.length || j < after.length) {
    if (i < before.length && j < after.length && before[i] === after[j]) {
      append('equal', before[i++]);
      j++;
    } else if (i < before.length && (j === after.length || table[(i + 1) * width + j] >= table[i * width + j + 1])) {
      append('delete', before[i++]);
    } else {
      append('insert', after[j++]);
    }
  }
  let differences = 0;
  let inChange = false;
  for (const part of parts) {
    if (part.type === 'equal' && part.text.trim()) inChange = false;
    else if (part.type !== 'equal' && part.text.trim() && !inChange) {
      differences++;
      inChange = true;
    }
  }
  return { parts, differences, identical: normalize(original) === normalize(answer) };
}

export function validStory(story) {
  if (!(story && typeof story.title === 'string' && story.title.length > 0 && story.title.length <= 120
    && typeof story.genre === 'string' && story.genre.length <= 100
    && typeof story.text === 'string' && story.text.length > 0 && story.text.length <= 10000
    && story.rules && typeof story.rules === 'object')) return false;
  // Правило мягкого допуска: категории с примерами могут отсутствовать,
  // но присутствующие обязаны быть валидными и хотя бы одна должна быть.
  let categories = 0;
  for (const key of Object.keys(RULE_LABELS)) {
    const items = story.rules[key];
    if (items === undefined) continue;
    if (!Array.isArray(items) || items.length === 0 || items.length > 12
      || !items.every(item => item && typeof item.quote === 'string' && item.quote.length > 0
        && typeof item.explanation === 'string' && item.explanation.length <= 1000 && story.text.includes(item.quote))) return false;
    categories++;
  }
  return categories > 0;
}
