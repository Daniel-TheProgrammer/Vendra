// Steady traffic through the edge while a deploy switches colours
// (.github/workflows/zero-downtime.yml). Any failed request fails the run.
//
//   BASE_URL=https://staging.example.com DURATION=5m k6 run tests/load/zero-downtime.js
//
// GET /health goes all the way through: Caddy, nginx, php-fpm, PostgreSQL,
// Redis. GET /up is the cheapest request PHP can answer. Both must keep
// answering 200 while one colour drains and the other takes over.

import http from 'k6/http';
import { check } from 'k6';

const BASE_URL = __ENV.BASE_URL || 'http://localhost:8088';

export const options = {
    scenarios: {
        steady: {
            executor: 'constant-arrival-rate',
            rate: Number(__ENV.RATE || 20),
            timeUnit: '1s',
            duration: __ENV.DURATION || '2m',
            preAllocatedVUs: 20,
            maxVUs: 100,
        },
    },
    thresholds: {
        // Zero means zero: not one failed request during the switch.
        http_req_failed: ['rate==0'],
        checks: ['rate==1'],
        http_req_duration: ['p(99)<2000'],
    },
    summaryTrendStats: ['avg', 'p(95)', 'p(99)', 'max'],
    // A rehearsal's edge has a self-signed certificate; a real one never does.
    insecureSkipTLSVerify: __ENV.INSECURE === 'true',
};

export default function () {
    const path = Math.random() < 0.5 ? '/health' : '/up';
    const response = http.get(`${BASE_URL}${path}`, {
        headers: { 'X-Request-Id': `k6-zero-downtime-${__VU}-${__ITER}` },
        tags: { path },
        timeout: '10s',
    });

    check(response, {
        'answered 200': (r) => r.status === 200,
    });
}
