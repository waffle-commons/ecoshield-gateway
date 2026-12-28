// bench/k6/scenarios/endurance.js — la charge de l'endurance : 72 h, puis quatre semaines.
//
// Lancé par l'outil du monorepo (bench/soak/soak.py), pas par perf-run.sh : il écrit son
// résumé dans RESULTS et une ligne JSON par requête en échec, que l'outil date pour savoir
// si elle tombe pendant une panne provoquée. `soak.js`, à côté, reste celui de perf-run.sh.
//
// Un débit d'arrivée FIXE (modèle ouvert), à travers le répartiteur (TARGET). Pour 100
// requêtes, 90 sont servies par la passerelle et 10 relayées au monolithe :
//
//   rescue   30   GET /api/products/42       une route reprise, sans base
//   dbread   30   GET /api/users/{id}        une route reprise qui lit la base
//   shield   30   GET /api/catalogue         une réponse du monolithe, servie par le cache
//   proxy    10   GET /api/orders/7?…        une route relayée, unique donc jamais en cache
//
// L'ordre ne vient jamais du hasard, l'identifiant lu non plus : deux runs envoient les mêmes
// requêtes. Les 10 000 lignes sont lues tour à tour, si bien qu'aucune ne revient avant que
// sa réponse n'ait quitté le cache (30 s) tant que `dbread` reste sous 333 requêtes par seconde.
//
// Le verdict ne vient pas de ce fichier : l'outil relève la mémoire, les connexions et les
// journaux, et calcule les pentes. Les seuils ci-dessous n'arrêtent rien ; ils font seulement
// apparaître chaque chemin dans le résumé.
import http from 'k6/http';
import { check } from 'k6';
import exec from 'k6/execution';
import { existingId, SEEDED_ROWS, TREND_STATS } from '../lib/common.js';

const BASE_URL = __ENV.TARGET || 'http://127.0.0.1:8099';
const RATE = parseInt(__ENV.RATE || '300', 10);
const DURATION = __ENV.DURATION || '72h';
const RUN_ID = __ENV.RUN_ID || new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z');
const RESULTS = __ENV.RESULTS || 'bench/results';
// Les utilisateurs virtuels que k6 peut ajouter quand les réponses ralentissent : deux secondes
// de débit pour une endurance, une seule pour une marche de l'échelle.
const MAX_VUS = parseInt(__ENV.MAX_VUS || String(RATE * 2), 10);

// 20 créneaux = 100 %, entrelacés pour que chaque moitié approche déjà le mélange.
const PATTERN = [
  'rescue', 'dbread', 'shield', 'rescue', 'dbread', 'shield', 'proxy', 'rescue', 'dbread', 'shield',
  'rescue', 'dbread', 'shield', 'rescue', 'dbread', 'shield', 'proxy', 'rescue', 'dbread', 'shield',
];

const get = (path, kind) => http.get(`${BASE_URL}${path}`, { tags: { kind } });

const requests = {
  rescue: () => get('/api/products/42', 'rescue'),
  dbread: (n) => get(`/api/users/${existingId(1 + (n % SEEDED_ROWS))}`, 'dbread'),
  shield: () => get('/api/catalogue', 'shield'),
  proxy: (n) => get(`/api/orders/7?nocache=${RUN_ID}-${n}`, 'proxy'),
};

const KINDS = Object.keys(requests);

export const options = {
  scenarios: {
    endurance: {
      executor: 'constant-arrival-rate',
      rate: RATE,
      timeUnit: '1s',
      duration: DURATION,
      preAllocatedVUs: Math.min(MAX_VUS, Math.max(20, Math.ceil(RATE / 2))),
      maxVUs: MAX_VUS,
      gracefulStop: '30s',
    },
  },
  summaryTrendStats: TREND_STATS,
  thresholds: Object.fromEntries(
    KINDS.flatMap((kind) => [
      [`http_req_duration{kind:${kind}}`, ['p(99)<2000']],
      [`http_req_failed{kind:${kind}}`, ['rate<0.001']],
    ]),
  ),
  discardResponseBodies: true,
};

// Le rang de la lecture parmi celles de la base : six par motif, dans l'ordre des créneaux.
const DB_SLOTS = PATTERN.reduce((ranks, kind, slot) => {
  if (kind === 'dbread') {
    ranks[slot] = Object.keys(ranks).length;
  }
  return ranks;
}, {});
const DB_PER_PATTERN = Object.keys(DB_SLOTS).length;

export default function () {
  const n = exec.scenario.iterationInTest;
  const slot = n % PATTERN.length;
  const kind = PATTERN[slot];
  const rank = kind === 'dbread' ? Math.floor(n / PATTERN.length) * DB_PER_PATTERN + DB_SLOTS[slot] : n;
  const response = requests[kind](rank);
  const ok = response.status === 200;
  check(response, { 'statut 200': () => ok }, { kind });
  if (!ok) {
    // Le format qu'attend soak.py (`--log-format=json`). Un statut 0 est une erreur de transport.
    console.warn(JSON.stringify({ soak_failure: true, kind, status: response.status, error: response.error_code }));
  }
}

export function handleSummary(data) {
  data.soak = { run_id: RUN_ID, target: BASE_URL, rate: RATE, duration: DURATION, pattern: PATTERN };
  const path = `${RESULTS}/endurance-ecoshield-${RUN_ID}.json`;
  const lines = KINDS.map((kind) => {
    const duration = data.metrics[`http_req_duration{kind:${kind}}`];
    const failed = data.metrics[`http_req_failed{kind:${kind}}`];
    const p99 = duration ? duration.values['p(99)'].toFixed(2) : 'n/a';
    const rate = failed ? (failed.values.rate * 100).toFixed(3) : 'n/a';
    return `  ${kind.padEnd(7)} p(99)=${p99} ms  échecs=${rate} %`;
  });
  const out = { stdout: ['', `endurance ${RUN_ID}`, ...lines, `  json -> ${path}`, ''].join('\n') };
  out[path] = JSON.stringify(data, null, 2);
  return out;
}
