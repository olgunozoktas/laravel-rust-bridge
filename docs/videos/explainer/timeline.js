'use strict';
const DURATION = 56; // seconds; render.swift reads window.__duration
const params = new URLSearchParams(location.search);
const rendering = params.has('render');
if (rendering) document.documentElement.classList.add('render');

const stage = document.getElementById('stage');
const counters = [...document.querySelectorAll('[data-count]')];
const easeOut = (x) => 1 - Math.pow(1 - x, 3);

function sceneStart(el) {
  const s = getComputedStyle(el.closest('.scene')).getPropertyValue('--s');
  return parseFloat(s) || 0;
}
const counterPlan = counters.map((el) => ({
  el,
  from: parseFloat(el.dataset.from),
  to: parseFloat(el.dataset.to),
  start: sceneStart(el) + parseFloat(el.dataset.at || '0'),
  dur: parseFloat(el.dataset.dur || '1'),
  dec: parseInt(el.dataset.dec || '0', 10),
  sep: el.hasAttribute('data-sep'),
}));

function format(v, dec, sep) {
  const s = v.toFixed(dec);
  return sep ? Number(s).toLocaleString('en-US', { minimumFractionDigits: dec, maximumFractionDigits: dec }) : s;
}

// The one clock: every CSS animation and every counter follows it.
function setTime(t) {
  const ms = t * 1000;
  for (const anim of document.getAnimations()) {
    anim.pause();
    anim.currentTime = ms;
  }
  for (const c of counterPlan) {
    const p = Math.min(1, Math.max(0, (t - c.start) / c.dur));
    c.el.textContent = format(c.from + (c.to - c.from) * easeOut(p), c.dec, c.sep);
  }
  clock.textContent = t.toFixed(1) + ' s';
}

function fit() {
  const f = Math.min(innerWidth / 1920, innerHeight / 1080);
  stage.style.setProperty('--fit', rendering ? 1 : f);
}

const clock = document.getElementById('clock');
const playBtn = document.getElementById('play');
let playing = !rendering && !matchMedia('(prefers-reduced-motion: reduce)').matches;
let t = parseFloat(params.get('t') || (playing ? '0' : '2.8'));
let last = performance.now();

function frame(now) {
  if (playing) {
    t += (now - last) / 1000;
    if (t > DURATION) t = 0;
    setTime(t);
  }
  last = now;
  requestAnimationFrame(frame);
}

playBtn.textContent = playing ? 'Pause' : 'Play';
playBtn.addEventListener('click', () => {
  playing = !playing;
  playBtn.textContent = playing ? 'Pause' : 'Play';
});
document.getElementById('restart').addEventListener('click', () => { t = 0; setTime(0); });

window.__duration = DURATION;
window.__setTime = setTime;
addEventListener('resize', fit);
fit();
setTime(t);
window.__ready = document.fonts.ready.then(() => { setTime(t); return true; });
if (!rendering) requestAnimationFrame(frame);
