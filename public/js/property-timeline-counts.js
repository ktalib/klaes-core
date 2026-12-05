(function () {
    if (window.__ptlBadgeCounts) return;
    window.__ptlBadgeCounts = true;
    if (typeof window.fetch !== 'function' || typeof window.IntersectionObserver !== 'function') return;

    var badgeSelector = '.timeline-badge, .timeline-open-link, .pra-timeline-btn, .cofo-timeline-btn,'
        + ' [data-timeline-badge], [onclick*="openPropertyTimeline"], a[href*="property-search/timeline"]';
    var carrierSelector = '[onclick*="openPropertyTimeline"], [data-timeline-badge], [data-prop-id],'
        + ' [data-file-number], [data-file-no], a[href*="property-search/timeline"]';
    var countPattern = /Timeline \((\d+)\)/;
    var maxParallel = 3;
    var countPromises = {};
    var requestQueue = [];
    var requestResolvers = {};
    var running = 0;
    var seenNodes = new WeakSet();

    function unquote(value) {
        return (value || '').replace(/\\'/g, "'").trim();
    }

    function identifiers(carrier) {
        var onclick = carrier.getAttribute('onclick') || '';
        var match = onclick.match(/openPropertyTimeline\(\s*'((?:\\'|[^'])*)'\s*(?:,\s*'((?:\\'|[^'])*)')?/);
        if (match) return { propId: unquote(match[1]), fileNumber: unquote(match[2]) };

        if (carrier.hasAttribute('data-timeline-badge')
            || carrier.hasAttribute('data-prop-id')
            || carrier.hasAttribute('data-file-number')
            || carrier.hasAttribute('data-file-no')) {
            return {
                propId: (carrier.getAttribute('data-prop-id') || '').trim(),
                fileNumber: (carrier.getAttribute('data-file-number')
                    || carrier.getAttribute('data-file-no') || '').trim()
            };
        }

        var href = carrier.getAttribute('href') || '';
        var queryStart = href.indexOf('?');
        if (queryStart === -1) return null;

        var params = new URLSearchParams(href.slice(queryStart + 1));
        return {
            propId: (params.get('prop_id') || '').trim(),
            fileNumber: (params.get('file_number') || '').trim()
        };
    }

    function pumpQueue() {
        while (running < maxParallel && requestQueue.length) {
            (function (key) {
                running++;
                var ids = JSON.parse(key);
                var params = new URLSearchParams();
                if (ids[0]) params.set('prop_id', ids[0]);
                if (ids[1]) params.set('file_number', ids[1]);

                fetch('/property-search/timeline-count?' + params.toString(), {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin'
                })
                    .then(function (response) {
                        if (!response.ok) throw new Error('HTTP ' + response.status);
                        return response.json();
                    })
                    .then(function (data) {
                        var count = data && Number.isFinite(Number(data.count)) ? Number(data.count) : null;
                        (requestResolvers[key] || []).forEach(function (resolve) { resolve(count); });
                    })
                    .catch(function (error) {
                        console.warn('Unable to load property timeline count', error);
                        (requestResolvers[key] || []).forEach(function (resolve) { resolve(null); });
                    })
                    .then(function () {
                        delete requestResolvers[key];
                        running--;
                        pumpQueue();
                    });
            })(requestQueue.shift());
        }
    }

    function countFor(key) {
        if (!countPromises[key]) {
            countPromises[key] = new Promise(function (resolve) {
                (requestResolvers[key] = requestResolvers[key] || []).push(resolve);
                requestQueue.push(key);
                pumpQueue();
            });
            countPromises[key].then(function (count) {
                if (count === null) delete countPromises[key];
            });
        }

        return countPromises[key];
    }

    function setTone(badge, count) {
        var tones = ['timeline-badge-muted', 'timeline-badge-info', 'timeline-badge-warn', 'timeline-badge-strong'];
        if (!tones.some(function (tone) { return badge.classList.contains(tone); })) return;

        tones.forEach(function (tone) { badge.classList.remove(tone); });
        badge.classList.add(count === 0 ? tones[0] : count > 15 ? tones[3] : count >= 6 ? tones[2] : tones[1]);
    }

    function applyCount(textNode, count) {
        if (count === null || !textNode.isConnected) return;

        var badge = textNode.parentNode && textNode.parentNode.closest
            ? textNode.parentNode.closest('.timeline-badge, [data-timeline-badge]')
            : null;
        var countSlot = badge ? badge.querySelector('[data-timeline-count]') : null;

        if (countSlot) {
            countSlot.textContent = ' (' + count + ')';
        } else {
            textNode.nodeValue = textNode.nodeValue.replace(countPattern, 'Timeline (' + count + ')');
        }

        if (badge) {
            setTone(badge, count);
            if (badge.hasAttribute('data-timeline-badge') && count === 0) {
                badge.classList.remove('bg-indigo-50', 'text-indigo-700', 'border-indigo-200', 'hover:bg-indigo-100');
                badge.classList.add('bg-gray-50', 'text-gray-400', 'border-gray-200', 'hover:bg-gray-100');
            }
        }
    }

    var visibleBadges = new IntersectionObserver(function (entries) {
        entries.forEach(function (entry) {
            if (!entry.isIntersecting) return;
            visibleBadges.unobserve(entry.target);

            var job = entry.target.__ptlJob;
            if (!job) return;
            job.fired = true;
            countFor(job.key).then(function (count) {
                job.nodes.forEach(function (node) { applyCount(node, count); });
            });
        });
    }, { rootMargin: '200px' });

    function scanBadges() {
        document.querySelectorAll(badgeSelector).forEach(function (badge) {
            var dynamicBadge = badge.matches('[data-timeline-badge]')
                && badge.querySelector('[data-timeline-count]');
            var walker = document.createTreeWalker(badge, NodeFilter.SHOW_TEXT, null);
            var node;

            while ((node = walker.nextNode())) {
                var hasCount = countPattern.test(node.nodeValue);
                var isDynamicLabel = dynamicBadge && node.nodeValue.trim() === 'Timeline';
                if (seenNodes.has(node) || (!hasCount && !isDynamicLabel)) continue;
                seenNodes.add(node);

                var carrier = node.parentNode.closest(carrierSelector);
                var ids = carrier ? identifiers(carrier) : null;
                if (!ids || (!ids.propId && !ids.fileNumber)) continue;

                var key = JSON.stringify([ids.propId, ids.fileNumber]);
                if (carrier.__ptlJob && carrier.__ptlJob.key === key) {
                    if (carrier.__ptlJob.fired) {
                        (function (textNode) {
                            countFor(key).then(function (count) { applyCount(textNode, count); });
                        })(node);
                    } else {
                        carrier.__ptlJob.nodes.push(node);
                    }
                    continue;
                }

                carrier.__ptlJob = { key: key, nodes: [node] };
                visibleBadges.observe(carrier);
            }
        });
    }

    var scanTimer = null;
    function scheduleScan() {
        if (scanTimer) return;
        scanTimer = setTimeout(function () {
            scanTimer = null;
            scanBadges();
        }, 250);
    }

    function start() {
        scanBadges();
        new MutationObserver(scheduleScan).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
