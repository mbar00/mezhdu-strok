import test from 'node:test';
import assert from 'node:assert/strict';
import { compareTexts, exerciseFor, makeExercise, nnOriginal, normalizeText, splitSentences, validStory } from '../js/trainer-core.js';
import { demoStory } from '../js/demo-story.js';

test('demonstration is a complete original fixture with all evidence', () => {
  assert.equal(validStory(demoStory), true);
  assert.ok([...demoStory.text].length >= 2800 && [...demoStory.text].length <= 3200);
  for (const items of Object.values(demoStory.rules)) {
    for (const item of items) assert.ok(demoStory.text.includes(item.quote));
  }
});
test('syntax strips exercise punctuation, hyphens and NN without corrupting case', () => {
  assert.equal(makeExercise('«НН, нн; длинный!» — (кто-то).'), 'Н н длиный! ктото.');
  assert.equal(makeExercise('Анна не знала, что кто-то здесь.'), 'Ана не знала что ктото здесь.');
  assert.equal(makeExercise('Сине-зеленый, по-прежнему; не‑хочу.'), 'Синезеленый попрежнему нехочу.');
});
test('exercise modes keep one shared original intact', () => {
  assert.equal(exerciseFor(demoStory, 'dictation'), '');
  assert.ok(!exerciseFor(demoStory, 'syntax').includes('нн'));
  const nn = exerciseFor(demoStory, 'nn');
  assert.ok(nn.includes('деревяной'));
  assert.ok(nn.includes('льняная'));
  assert.ok(nn.includes(','));
  assert.ok(nnOriginal(demoStory).includes('деревянной'));
  assert.ok(demoStory.text.includes('деревянной'));
});
test('punctuation comparison is whitespace and typographic quote insensitive', () => {
  assert.equal(normalizeText(' «Да!»\n — сказала она. '), '"Да!" - сказала она.');
  assert.equal(compareTexts('«Да!» — сказала она.', '"Да!" - сказала она.').identical, true);
  assert.equal(compareTexts('Он пришёл.\n\nОна ушла.', 'Он пришёл. Она ушла.').identical, true);
});
test('syntax comparison ignores removed hyphens while dictation keeps them', () => {
  const original = 'Сине-зеленый по-прежнему.';
  const answer = makeExercise(original);
  assert.equal(compareTexts(original, answer).identical, false);
  assert.equal(compareTexts(original, answer, true).identical, true);
  assert.equal(compareTexts('Сине-зеленый, по-прежнему.', 'Синезеленый, попрежнему.', true).identical, true);
  assert.equal(compareTexts('кто-то', 'ктото', true).identical, true);
  assert.equal(compareTexts('Он — пришёл.', makeExercise('Он — пришёл.'), true).identical, true);
  assert.equal(compareTexts('кто-то', 'ктото').identical, false);
});
test('comparison preserves casing, ё, punctuation and NN differences', () => {
  for (const [original, answer] of [['Пришёл', 'Пришел'], ['Он', 'он'], ['Дом, сад.', 'Дом сад.'], ['длинный', 'длиный']]) {
    const result = compareTexts(original, answer);
    assert.equal(result.identical, false);
    assert.ok(result.differences > 0);
    assert.equal(result.parts.filter(part => part.type !== 'insert').map(part => part.text).join(''), normalizeText(original));
    assert.equal(result.parts.filter(part => part.type !== 'delete').map(part => part.text).join(''), normalizeText(answer));
  }
});
test('empty comparisons and malicious markup remain inert string data', () => {
  assert.equal(compareTexts('', '').identical, true);
  assert.equal(compareTexts('Текст', '').parts[0].type, 'delete');
  const result = compareTexts('Текст', '<img src=x onerror=alert(1)>');
  assert.equal(result.parts.filter(part => part.type !== 'delete').map(part => part.text).join(''), '<img src=x onerror=alert(1)>');
});
test('comparison rejects unreasonably large token matrices', () => {
  assert.throws(() => compareTexts('а '.repeat(2000), 'б '.repeat(2000)), /Слишком большой/);
});
test('sentences keep direct speech punctuation and no empty ending', () => {
  const parts = splitSentences('Он сказал: «Здравствуй!» Потом сел.\n\nОна улыбнулась.');
  assert.equal(parts.length, 3);
  assert.equal(parts[0], 'Он сказал: «Здравствуй!»');
  assert.ok(parts.every(Boolean));
});
test('stored data is validated before restoration', () => {
  for (const bad of [null, {}, { ...demoStory, text: null }, { ...demoStory, rules: { ...demoStory.rules, nn: [null] } }, { ...demoStory, rules: { ...demoStory.rules, nn: [{ quote: '', explanation: '' }] } }]) {
    assert.equal(validStory(bad), false);
  }
});
