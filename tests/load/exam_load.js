/**
 * k6 Load Test — DY Patil Polytechnic Online Examination System
 *
 * Scenarios:
 *   1. lab_exam_40     : 40 students start concurrently, answer with autosave, submit staggered.
 *   2. burst_submit_40 : 40 students start and submit near-simultaneously.
 *   3. stress_80       : Optional stress test (enable via STRESS_VUS=60..80).
 *
 * Usage (ONLY against an isolated staging or disposable test environment — NEVER live exams):
 *   k6 run -e BASE_URL=https://staging-exam.example.edu \
 *          -e QUIZ_ID=1 \
 *          -e STUDENT_PASS='TestPass#2026' \
 *          -e ROLL_PREFIX='LD-' \
 *          tests/load/exam_load.js
 *
 * Optional stress run:
 *   k6 run -e BASE_URL=... -e QUIZ_ID=1 -e STUDENT_PASS=... -e SCENARIO=stress -e STRESS_VUS=80 tests/load/exam_load.js
 *
 * Prerequisites:
 *   - Pre-create student accounts: <ROLL_PREFIX>01 .. <ROLL_PREFIX>80 with STUDENT_PASS.
 *   - Publish & snapshot-lock QUIZ_ID with an active availability window and enough max_attempts.
 *   - Export/verify baseline DB backup before running.
 */
import http from 'k6/http';
import { check, sleep, group } from 'k6';
import { Trend, Rate } from 'k6/metrics';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8080').replace(/\/+$/, '');
const QUIZ_ID = __ENV.QUIZ_ID || '1';
const STUDENT_PASS = __ENV.STUDENT_PASS || '';
const ROLL_PREFIX = __ENV.ROLL_PREFIX || 'LD-';
const SCENARIO = (__ENV.SCENARIO || 'standard').toLowerCase();
const STRESS_VUS = parseInt(__ENV.STRESS_VUS || '80', 10);

const startDuration = new Trend('exam_start_ms', true);
const autosaveDuration = new Trend('exam_autosave_ms', true);
const submitDuration = new Trend('exam_submit_ms', true);
const flowErrors = new Rate('exam_flow_errors');

export const options = {
  scenarios: SCENARIO === 'stress'
    ? {
        stress_exam: {
          executor: 'per-vu-iterations',
          vus: STRESS_VUS,
          iterations: 1,
          maxDuration: '5m',
          exec: 'runExamFlow',
          env: { SUBMIT_MODE: 'staggered' },
        },
      }
    : SCENARIO === 'burst'
      ? {
          burst_submit_40: {
            executor: 'per-vu-iterations',
            vus: 40,
            iterations: 1,
            maxDuration: '4m',
            exec: 'runExamFlow',
            env: { SUBMIT_MODE: 'burst' },
          },
        }
      : {
          lab_exam_40: {
            executor: 'per-vu-iterations',
            vus: 40,
            iterations: 1,
            maxDuration: '5m',
            exec: 'runExamFlow',
            env: { SUBMIT_MODE: 'staggered' },
          },
        },
  thresholds: {
    http_req_failed: ['rate<0.01'],
    exam_flow_errors: ['rate<0.01'],
    exam_start_ms: ['p(95)<2000'],
    exam_autosave_ms: ['p(95)<1000'],
    exam_submit_ms: ['p(95)<2500'],
  },
};

function extractCsrf(html) {
  const m = String(html || '').match(/name=["']csrf_token["']\s+value=["']([a-f0-9]+)["']/i);
  return m ? m[1] : '';
}

function extractAttemptId(html) {
  const m = String(html || '').match(/data-attempt-id=["'](\d+)["']/i);
  return m ? m[1] : '';
}

function extractQuestionsAndOptions(html) {
  const pairs = [];
  const re = /<input[^>]+type=["']radio["'][^>]+name=["']ans\[(\d+)\]["'][^>]+value=["'](\d+)["']/gi;
  const seen = new Set();
  let m;
  while ((m = re.exec(String(html || ''))) !== null) {
    if (!seen.has(m[1])) {
      seen.add(m[1]);
      pairs.push({ qid: m[1], oid: m[2] });
    }
  }
  return pairs;
}

export function runExamFlow() {
  if (!STUDENT_PASS) {
    throw new Error('Set STUDENT_PASS environment variable for pre-created test accounts.');
  }

  const jar = http.cookieJar();
  const roll = `${ROLL_PREFIX}${String(__VU).padStart(2, '0')}`;
  const submitMode = __ENV.SUBMIT_MODE || 'staggered';
  let okAll = true;

  // 1) Student sign-in
  group('login', () => {
    const lp = http.get(`${BASE_URL}/login.php`, { jar });
    const csrf = extractCsrf(lp.body);
    const res = http.post(
      `${BASE_URL}/login.php`,
      { csrf_token: csrf, identifier: roll, password: STUDENT_PASS },
      { jar, redirects: 3 }
    );
    const ok = check(res, {
      'login HTTP 200': (r) => r.status === 200,
      'landed on dashboard': (r) => r.url.includes('dashboard.php'),
    });
    if (!ok) okAll = false;
  });

  if (!okAll) {
    flowErrors.add(1);
    return;
  }

  // 2) Instructions + concurrent exam start
  let attemptId = '';
  let examCsrf = '';
  let qPairs = [];
  group('start_exam', () => {
    const inst = http.get(`${BASE_URL}/exam-instructions.php?quiz=${QUIZ_ID}`, { jar });
    const csrf = extractCsrf(inst.body);
    const t0 = Date.now();
    const res = http.post(
      `${BASE_URL}/take-exam.php?quiz=${QUIZ_ID}`,
      { csrf_token: csrf, acknowledge: '1' },
      { jar, redirects: 2 }
    );
    startDuration.add(Date.now() - t0);
    attemptId = extractAttemptId(res.body);
    examCsrf = extractCsrf(res.body);
    qPairs = extractQuestionsAndOptions(res.body);
    const ok = check(res, {
      'start HTTP 200': (r) => r.status === 200,
      'valid attempt_id': () => attemptId !== '',
      'questions loaded': () => qPairs.length > 0,
      'no answer key leaked': (r) => !String(r.body).includes('is_correct'),
    });
    if (!ok) okAll = false;
  });

  if (!okAll) {
    flowErrors.add(1);
    return;
  }

  // 3) Simulate question navigation & continuous autosave
  group('autosave_answers', () => {
    const sample = qPairs.slice(0, Math.min(qPairs.length, 15));
    for (const pair of sample) {
      const t0 = Date.now();
      const res = http.post(
        `${BASE_URL}/autosave-answer.php`,
        {
          csrf_token: examCsrf,
          attempt_id: attemptId,
          quiz_id: QUIZ_ID,
          question_id: pair.qid,
          option_id: pair.oid,
        },
        {
          jar,
          headers: { Accept: 'application/json', 'X-CSRF-Token': examCsrf },
        }
      );
      autosaveDuration.add(Date.now() - t0);
      const ok = check(res, {
        'autosave HTTP 200': (r) => r.status === 200,
        'autosave ok:true': (r) => String(r.body).includes('"ok":true'),
      });
      if (!ok) okAll = false;
      sleep(submitMode === 'burst' ? 0.2 : 0.4 + Math.random() * 0.8);
    }
  });

  // 4) Staggered vs burst final submission
  if (submitMode === 'staggered') {
    sleep(Math.random() * 5);
  }
  group('submit_exam', () => {
    const t0 = Date.now();
    const res = http.post(
      `${BASE_URL}/submit-exam.php`,
      {
        csrf_token: examCsrf,
        attempt_id: attemptId,
        quiz_id: QUIZ_ID,
      },
      { jar, redirects: 3 }
    );
    submitDuration.add(Date.now() - t0);
    const ok = check(res, {
      'submit HTTP 200': (r) => r.status === 200,
      'redirected to result': (r) => r.url.includes('result.php'),
    });
    if (!ok) okAll = false;
  });

  flowErrors.add(okAll ? 0 : 1);
}
