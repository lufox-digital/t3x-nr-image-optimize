// SPDX-License-Identifier: GPL-3.0-or-later
// SPDX-FileCopyrightText: Lufox Digital GmbH

/*
 * Replaces the placeholder of an image variant by the variant when it is
 * finished. SourceSetViewHelper adds this file to pages with variants when the
 * setting "pendingVariantReload" is on.
 *
 * On any error the page stays as it is.
 */
(() => {
    const PATH = '/processed/';

    /** Rounds without a finished variant until the script gives up for this page. */
    const MAX_IDLE_ROUNDS = 5;

    /** Unfinished variants that end a round; the others wait for the next one. */
    const MAX_UNFINISHED_PER_ROUND = 2;

    /** A question without an answer ends the script after this time. It is long, because a question can create the variant. */
    const MAX_SECONDS_PER_QUESTION = 30;

    /** Addresses of variants whose placeholder is displayed: not asked for yet, and asked for without success. */
    const unasked = new Set();
    const waiting = new Set();

    /** Addresses of finished variants. */
    const finished = new Set();

    let idleRounds = 0;
    let isActive = false;

    /** Seconds until the next round: from the last "Retry-After" header, 2 before the first one. */
    let pause = 2;

    const hasOneColor = (img) => {
        // A new canvas for each image: one that a script may not read makes its canvas unreadable for good.
        const canvas = document.createElement('canvas');
        canvas.width = 8;
        canvas.height = 8;
        const context = canvas.getContext('2d');
        context.drawImage(img, 0, 0, 8, 8);

        return context.getImageData(0, 0, 8, 8).data.every((value, index, all) => value === all[index % 4]);
    };

    const isPlaceholder = (img, url) => {
        // Not every browser gives a script the status of an image. The entries hold the questions of this script too.
        const status = performance.getEntriesByName(url).findLast((entry) => entry.initiatorType !== 'fetch')?.responseStatus;

        if (status) {
            return status === 503;
        }

        return img.naturalWidth === 0 || hasOneColor(img);
    };

    // Not document.images: an image with the name "images" takes its place.
    const getImages = () => document.querySelectorAll('img');

    const isSameAddress = (value, url) => {
        try {
            return new URL(value, document.baseURI).href === url;
        } catch {
            return false;
        }
    };

    const markInSrcset = (element, url) => {
        const srcset = element.getAttribute('srcset');

        if (srcset === null) {
            return;
        }

        // Each candidate: the address, then a comma or a descriptor.
        const changed = srcset.replace(/([^\t\n\f\r ,](?:[^\t\n\f\r ]*[^\t\n\f\r ,])?)(,+|[\t\n\f\r ]+[^,]*)?/g, (candidate, address, rest = '') => (
            isSameAddress(address, url) ? address + '#1' + rest : candidate
        ));

        if (changed !== srcset) {
            element.setAttribute('srcset', changed);
        }
    };

    /*
     * Firefox and Safari do not request an address again that is displayed in
     * the page, but they do so for the address with a fragment. All other
     * candidates of the image stay, so the browser can still choose.
     */
    const show = (url) => {
        for (const img of getImages()) {
            if (img.currentSrc !== url) {
                continue;
            }

            if (img.parentElement?.localName === 'picture') {
                img.parentElement.querySelectorAll('source').forEach((source) => markInSrcset(source, url));
            }

            markInSrcset(img, url);

            const src = img.getAttribute('src');

            if (src && isSameAddress(src, url)) {
                img.setAttribute('src', src.trim() + '#1');
            }
        }
    };

    const whenVisible = () => new Promise((resolve) => {
        if (!document.hidden) {
            resolve();

            return;
        }

        const onChange = () => {
            if (!document.hidden) {
                document.removeEventListener('visibilitychange', onChange);
                resolve();
            }
        };
        document.addEventListener('visibilitychange', onChange);
    });

    /*
     * Asks for one variant after the other, also for those that are added in
     * the meantime. The first question goes to the one that waits for the
     * longest time, and after an unfinished one the next goes to a new one.
     * Returns the seconds until the next round, or 0 if there is none.
     */
    const askRound = async () => {
        const askedNow = new Set();
        let unfinished = 0;
        let hasFinished = false;

        while (unfinished < MAX_UNFINISHED_PER_ROUND) {
            const order = unfinished === 0 ? [...waiting, ...unasked] : [...unasked, ...waiting];
            const url = order.find((address) => !askedNow.has(address));

            if (url === undefined) {
                break;
            }

            askedNow.add(url);
            await whenVisible();

            // "wait=0": the server does not wait for another request that creates the variant.
            const response = await fetch(url, {
                method: 'HEAD',
                headers: { Prefer: 'wait=0' },
                // The address of a finished variant does not redirect. The one of a placeholder can, to the original.
                redirect: 'manual',
                signal: AbortSignal.timeout(MAX_SECONDS_PER_QUESTION * 1000),
            });
            unasked.delete(url);
            waiting.delete(url);

            if (response.ok) {
                hasFinished = true;
                finished.add(url);
                show(url);
            } else {
                const retryAfter = Number(response.headers.get('Retry-After'));
                unfinished++;

                if (response.status === 503 && retryAfter > 0) {
                    waiting.add(url);
                    pause = retryAfter;
                }
            }
        }

        idleRounds = hasFinished ? 0 : idleRounds + 1;

        if (unasked.size + waiting.size === 0 || idleRounds >= MAX_IDLE_ROUNDS) {
            return 0;
        }

        return pause * 2 ** Math.max(0, idleRounds - 1);
    };

    const run = async () => {
        if (isActive || idleRounds >= MAX_IDLE_ROUNDS) {
            return;
        }

        isActive = true;

        try {
            while (unasked.size + waiting.size > 0) {
                const seconds = await askRound();

                if (seconds === 0) {
                    break;
                }

                await new Promise((resolve) => {
                    setTimeout(resolve, seconds * 1000);
                });
            }
        } catch {
            // No connection, no answer in time, or a Content Security Policy forbids the request.
            idleRounds = MAX_IDLE_ROUNDS;
        }

        unasked.clear();
        waiting.clear();
        isActive = false;
    };

    const check = (img) => {
        const url = img.currentSrc;

        if (!url || url.includes('#')) {
            return;
        }

        try {
            const { origin, pathname, username, password } = new URL(url);

            // fetch() refuses an address with a user name.
            if (origin !== location.origin || username || password || !pathname.startsWith(PATH) || !isPlaceholder(img, url)) {
                return;
            }
        } catch {
            // The address is not valid, or the browser does not let a script read the image.
            return;
        }

        if (finished.has(url)) {
            show(url);

            return;
        }

        if (!waiting.has(url)) {
            unasked.add(url);
        }

        void run();
    };

    const onImageEvent = (event) => {
        if (event.target instanceof HTMLImageElement) {
            check(event.target);
        }
    };

    // Both events do not bubble. An image without a placeholder fires "error".
    document.addEventListener('load', onImageEvent, true);
    document.addEventListener('error', onImageEvent, true);

    for (const img of getImages()) {
        if (img.complete) {
            check(img);
        }
    }
})();