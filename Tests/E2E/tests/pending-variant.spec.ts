// SPDX-License-Identifier: GPL-3.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

import { test, expect, type APIRequestContext, type Page } from '@playwright/test';
import { reset } from '../lib/bench';

/**
 * A page whose variants are still being created: the control endpoint of the
 * instance holds the processing locks, as another request would.
 */

const PAGE = '/bench/ext-pending';

/** The same page with a Content Security Policy that permits no fetch(). */
const PAGE_WITH_POLICY = '/bench/ext-pending-policy';
const IMAGES = 3;

interface Question {
  path: string;
  prefer: string | null;
  time: number;
}

/**
 * Holds the locks of all variants of the page. Resolves when they are taken;
 * the function it returns waits until they are free. (A promise in its place
 * would be awaited together with this one.)
 */
async function holdLocks(request: APIRequestContext, base: string, milliseconds: number): Promise<() => Promise<unknown>> {
  const html = await (await request.get(base + PAGE)).text();
  const urls = [...new Set([...html.matchAll(/\/processed\/[^\s",]+/g)].map((match) => match[0].replaceAll('&amp;', '&')))];
  expect(urls.length).toBeGreaterThan(IMAGES);

  const signal = `${Date.now()}`;
  const query = new URLSearchParams([['action', 'hold'], ['ms', String(milliseconds)], ['signal', signal]]);
  for (const url of urls) {
    query.append('paths[]', decodeURIComponent(new URL(url, base).pathname));
  }
  const held = async () => (await request.get(`${base}/_bench/${signal}.held`)).status() === 200;
  const answer = request.get(`${base}/_bench/control.php?${query}`, { timeout: 120_000 });

  // A question for a variant would create it if it came before the lock.
  await expect.poll(held, { intervals: [100] }).toBe(true);
  expect((await request.head(base + urls.at(-1), { headers: { Prefer: 'wait=0' } })).status()).toBe(503);

  return async () => {
    // For a long time, the answer is an error of Apache that comes too early.
    await answer;
    await expect.poll(held, { timeout: 60_000 }).toBe(false);
  };
}

/** The images that show more than one color, which no placeholder does. */
async function finishedImages(page: Page, selector = 'img'): Promise<number> {
  return page.evaluate((images) => {
    const context = Object.assign(document.createElement('canvas'), { width: 8, height: 8 }).getContext('2d')!;
    return [...document.querySelectorAll<HTMLImageElement>(images)].filter((img) => {
      if (!img.naturalWidth) {
        return false;
      }
      context.clearRect(0, 0, 8, 8);
      context.drawImage(img, 0, 0, 8, 8);
      return context.getImageData(0, 0, 8, 8).data.some((value, index, all) => value !== all[index % 4]);
    }).length;
  }, selector);
}

function questions(page: Page): Question[] {
  const seen: Question[] = [];
  page.on('request', (request) => {
    if (request.method() === 'HEAD') {
      seen.push({ path: new URL(request.url()).pathname, prefer: request.headers()['prefer'] ?? null, time: Date.now() });
    }
  });
  return seen;
}

async function candidateAfterResize(page: Page): Promise<string> {
  await page.setViewportSize({ width: 2400, height: 800 });
  await page.waitForTimeout(3000);
  return page.locator('img').first().evaluate((img: HTMLImageElement) => new URL(img.currentSrc).pathname);
}

/** Answers the questions for the images of addPlaceholders(). Null: no connection. Undefined: no answer at all. */
async function answerQuestions(
  page: Page,
  answer: (path: string) => { status: number; headers?: Record<string, string> } | null | undefined,
): Promise<void> {
  const pixel = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
  await page.route('**/processed/limit/**', (route) => {
    if (route.request().method() !== 'HEAD') {
      return route.fulfill({ status: 503, contentType: 'image/png', body: Buffer.from(pixel, 'base64') });
    }
    const chosen = answer(new URL(route.request().url()).pathname);
    if (chosen === undefined) {
      return;
    }
    return chosen === null ? route.abort() : route.fulfill(chosen);
  });
}

async function addPlaceholders(page: Page, from: number, to: number): Promise<void> {
  await page.evaluate(([start, end]) => {
    for (let i = start; i < end; i++) {
      document.body.append(Object.assign(new Image(), { src: `/processed/limit/${i}.jpg` }));
    }
  }, [from, to]);
}

const top = (page: Page) => page.locator('#after').evaluate((element) => element.getBoundingClientRect().top);

test.describe.configure({ timeout: 90_000 });

let base = '';

test.beforeEach(async ({ baseURL, request }) => {
  base = (baseURL as string).replace(/\/$/, '');
  await reset(request, base, { caches: true, variants: true });
});

test('finished variants replace their placeholders and keep the other candidates', async ({ page, request }) => {
  const released = await holdLocks(request, base, 6000);
  const seen = questions(page);
  await page.goto(base + PAGE, { waitUntil: 'load' });

  expect(await finishedImages(page)).toBe(0);
  const topBefore = await top(page);
  const srcset = await page.locator('img').first().getAttribute('srcset');

  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);
  await released();

  expect(await top(page)).toBe(topBefore);
  expect(seen.length).toBeGreaterThan(0);
  expect(seen.every((question) => question.prefer === 'wait=0')).toBe(true);
  expect((await page.locator('img').first().getAttribute('srcset'))?.replace('#1', '')).toBe(srcset);

  // After a resize, the browser chooses among the candidates as it does on a
  // page that never had a placeholder. (WebKit keeps the first one there too.)
  const chosen = await candidateAfterResize(page);
  await page.setViewportSize({ width: 1280, height: 720 });
  await page.goto(base + PAGE, { waitUntil: 'load' });
  expect(chosen).toBe(await candidateAfterResize(page));
});

test('a page with finished variants sends no question', async ({ page }) => {
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);

  const seen = questions(page);
  await page.reload({ waitUntil: 'load' });
  await page.waitForTimeout(3000);

  expect(await finishedImages(page)).toBe(IMAGES);
  expect(seen).toEqual([]);
});

test('questions end when no variant is finished', async ({ page, request }) => {
  test.setTimeout(180_000);
  const released = await holdLocks(request, base, 80_000);
  const seen = questions(page);
  await page.goto(base + PAGE, { waitUntil: 'load' });
  // Five rounds take 30 seconds. A sixth one would start 32 seconds later.
  await page.waitForTimeout(70_000);

  // Two unfinished variants end each of the five rounds. The first round can
  // have one only, if the other placeholders arrive later.
  expect(seen.length).toBeGreaterThanOrEqual(9);
  expect(seen.length).toBeLessThanOrEqual(10);
  expect(seen.at(-1)!.time - seen[0].time).toBeGreaterThan(28_000);
  expect(new Set(seen.map((question) => question.path)).size).toBe(IMAGES);
  await released();
});

test('nothing is asked while the page is hidden', async ({ page, request }) => {
  await page.addInitScript(() => {
    let hidden = true;
    Object.defineProperty(document, 'hidden', { get: () => hidden });
    Object.assign(window, {
      showPage: () => {
        hidden = false;
        document.dispatchEvent(new Event('visibilitychange'));
      },
    });
  });
  const released = await holdLocks(request, base, 3000);
  const seen = questions(page);
  await page.goto(base + PAGE, { waitUntil: 'load' });
  expect(await finishedImages(page)).toBe(0);
  await released();
  await page.waitForTimeout(2000);
  expect(seen).toEqual([]);

  await page.evaluate(() => (window as unknown as { showPage: () => void }).showPage());
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);
});

test('other spellings of an address are found, and an image that cannot be checked is left out', async ({ page, request }) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  const released = await holdLocks(request, base, 6000);
  await page.goto(base + PAGE, { waitUntil: 'load' });

  await page.evaluate(() => {
    const [first, second, third] = [...document.querySelectorAll('img')].map((img) => img.getAttribute('src'));
    const withUser = new URL(first!, location.href);
    withUser.username = 'user';
    withUser.password = 'password';
    document.querySelector('#after')!.insertAdjacentHTML('afterend', [
      `<img alt="" name="images" src="http://">`,
      `<img alt="" src="${withUser.href}">`,
      `<img alt="" class="other" src="${second} ">`,
      `<img alt="" class="other" srcset="/not-chosen.jpg 9x,${third} 1x">`,
      `<picture><source srcset="${first}, /not-chosen.jpg 9x"><img alt="" class="other" src="/not-chosen.jpg"></picture>`,
    ].join(''));
  });
  await expect.poll(() => finishedImages(page, 'img.other'), { timeout: 30_000 }).toBe(3);
  await released();
  expect(await finishedImages(page, 'img[alt^=Photo]')).toBe(IMAGES);
  expect(await page.locator('img.other').first().evaluate((img: HTMLImageElement) => img.currentSrc)).toMatch(/sig=[0-9a-f]+#1$/);
  expect(errors).toEqual([]);
});

// These answers do not come from the processor in this test: a proxy can send
// them, and no fixture can make the processor fail in this way.
for (const [name, answer, seconds, fewest] of [
  ['an error', { status: 500 }, 32, 9],
  ['a placeholder', { status: 503, headers: { 'Retry-After': '1' } }, 18, 9],
  ['missing', null, 3, 1],
] as const) {
  test(`a page asks 10 times at most when the answers are ${name}`, async ({ page }) => {
    await answerQuestions(page, () => answer);
    await page.goto(base + PAGE, { waitUntil: 'load' });
    await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);
    const seen = questions(page);

    await addPlaceholders(page, 0, 30);
    await page.waitForTimeout(seconds * 1000);
    for (let i = 30; i < 45; i++) {
      await addPlaceholders(page, i, i + 1);
      await page.waitForTimeout(300);
    }

    expect(seen.length).toBeGreaterThanOrEqual(fewest);
    expect(seen.length).toBeLessThanOrEqual(10);
  });
}

test('variants that are finished one after the other are all shown', async ({ page }) => {
  let start = 0;
  await answerQuestions(page, (path) => {
    start ||= Date.now();
    const seconds = 2 * (Number(path.match(/(\d+)\.jpg$/)![1]) + 1);
    return Date.now() - start >= seconds * 1000 ? { status: 200 } : { status: 503, headers: { 'Retry-After': '1' } };
  });
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);

  await addPlaceholders(page, 0, 12);
  await expect(page.locator('img[src^="/processed/limit/"][src$="#1"]')).toHaveCount(12, { timeout: 45_000 });
});

test('variants that are not finished do not hold back the others', async ({ page }) => {
  await answerQuestions(page, (path) =>
    /\/[01]\.jpg$/.test(path) ? { status: 503, headers: { 'Retry-After': '1' } } : { status: 200 },
  );
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);

  await addPlaceholders(page, 0, 6);
  await expect(page.locator('img[src^="/processed/limit/"][src$="#1"]')).toHaveCount(4, { timeout: 15_000 });
});

test('a finished variant is asked for once, however often the page adds it', async ({ page }) => {
  await answerQuestions(page, () => ({ status: 200 }));
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);
  const seen = questions(page);

  for (let i = 1; i <= 5; i++) {
    await addPlaceholders(page, 0, 1);
    await expect(page.locator('img[src="/processed/limit/0.jpg#1"]')).toHaveCount(i);
    await page.waitForTimeout(200);
  }
  expect(seen).toHaveLength(1);
});

test('an address in srcset ends at the white space of HTML only', async ({ page }) => {
  await answerQuestions(page, () => ({ status: 200 }));
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await page.evaluate(() => {
    const image = new Image();
    image.className = 'other';
    image.srcset = '/processed/limit/a' + String.fromCharCode(0xa0) + 'b.jpg 1x, /processed/limit/c.jpg 9x';
    document.body.append(image);
  });
  await expect(page.locator('img.other')).toHaveAttribute('srcset', /b\.jpg#1 1x, \/processed\/limit\/c\.jpg 9x$/);
});

test('images that fail or cannot be read do not hold back the others', async ({ page }) => {
  await answerQuestions(page, (path) => ({ status: path.endsWith('/2.jpg') ? 200 : 500 }));
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);

  const redirectedTo = page.waitForResponse('**/fileadmin/benchmark/photo-01.jpg');
  await page.evaluate(async () => {
    const image = Object.assign(new Image(), { src: '/processed/other-host.jpg' });
    document.body.append(image);
    await image.decode();
  });
  expect(new URL((await redirectedTo).url()).host).not.toBe(new URL(base).host);

  await addPlaceholders(page, 0, 3);
  await expect(page.locator('img[src="/processed/limit/2.jpg#1"]')).toHaveCount(1, { timeout: 10_000 });
});

test('a redirect to the original is no finished variant', async ({ page }) => {
  await answerQuestions(page, () => ({ status: 200 }));
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);

  await page.evaluate(async () => {
    const image = Object.assign(new Image(), { src: '/processed/redirected.png', className: 'other' });
    document.body.append(image);
    await image.decode();
  });
  await addPlaceholders(page, 0, 1);
  await expect(page.locator('img[src="/processed/limit/0.jpg#1"]')).toHaveCount(1);
  await expect(page.locator('img.other')).toHaveAttribute('src', '/processed/redirected.png');
});

test('a question without an answer ends after 30 seconds, and no other follows', async ({ page }) => {
  await answerQuestions(page, () => undefined);
  await page.goto(base + PAGE, { waitUntil: 'load' });
  await expect.poll(() => finishedImages(page), { timeout: 30_000 }).toBe(IMAGES);
  const seen = questions(page);
  const ended = page.waitForEvent('requestfailed', { predicate: (request) => request.method() === 'HEAD', timeout: 45_000 });

  await addPlaceholders(page, 0, 3);
  await ended;
  await addPlaceholders(page, 3, 6);
  await page.waitForTimeout(3000);
  expect(seen).toHaveLength(1);
});

for (const failure of ['no JavaScript', 'no connect-src', 'no connection'] as const) {
  test(`the page keeps its placeholders with ${failure}`, async ({ browser, request }) => {
    const context = await browser.newContext({ javaScriptEnabled: failure !== 'no JavaScript' });
    const page = await context.newPage();
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));

    if (failure === 'no connection') {
      await page.route('**/processed/**', (route) => (route.request().method() === 'HEAD' ? route.abort() : route.continue()));
    }

    const address = base + (failure === 'no connect-src' ? PAGE_WITH_POLICY : PAGE);
    const released = await holdLocks(request, base, 5000);
    const statuses: number[] = [];
    page.on('response', (response) => {
      if (response.url().includes('/processed/') && response.request().method() === 'GET') {
        statuses.push(response.status());
      }
    });
    const policy = (await page.goto(address, { waitUntil: 'load' }))?.headers()['content-security-policy'];
    expect(policy !== undefined).toBe(failure === 'no connect-src');
    await released();
    await page.waitForTimeout(3000);

    const boxes = await Promise.all((await page.locator('img').all()).map((img) => img.boundingBox()));
    expect(boxes).toHaveLength(IMAGES);
    for (const box of boxes) {
      expect(box?.height).toBeCloseTo(((box?.width ?? 0) * 200) / 320, 0);
    }
    expect(statuses.length).toBeGreaterThanOrEqual(IMAGES);
    expect(new Set(statuses)).toEqual(new Set([503]));
    expect(errors).toEqual([]);
    await context.close();
  });
}
