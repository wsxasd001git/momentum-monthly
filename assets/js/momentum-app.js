(function () {
'use strict';

const { createElement, useState, useMemo, useEffect, useLayoutEffect, useRef, useCallback,
        useContext, createContext, Fragment } = window.React;
const html = window.htm.bind(createElement);

// ─── Computation helpers ──────────────────────────────────────────────

function parseExcelDate(val) {
    if (val instanceof Date) return val;
    if (typeof val === 'number') {
        return new Date(Math.round((val - 25569) * 86400000));
    }
    return new Date(val);
}

function formatDate(date) {
    return date.toISOString().split('T')[0];
}

// ─── Shortcode default parsers ────────────────────────────────────────
// Read a value from the root element's data-* attributes. An empty/absent
// attribute means "use the built-in fallback"; numbers are clamped to the
// range of their slider so a bad shortcode value can't break the control.

function dsBool(raw, fallback) {
    if (raw === undefined || raw === null || raw === '') return fallback;
    const v = String(raw).trim().toLowerCase();
    return v === '1' || v === 'true' || v === 'yes' || v === 'on';
}

function dsInt(raw, fallback, min, max) {
    if (raw === undefined || raw === null || String(raw).trim() === '') return fallback;
    let n = parseInt(raw, 10);
    if (!isFinite(n)) return fallback;
    if (min !== undefined) n = Math.max(min, n);
    if (max !== undefined) n = Math.min(max, n);
    return n;
}

function buildIndexes(pricesRaw, dividendsRaw, allowedTickers) {
    if (!pricesRaw || pricesRaw.length === 0) return null;

    let tickers = Object.keys(pricesRaw[0]).filter(k => k !== 'Time');
    // Restrict the universe to the tickers passed via the shortcode's
    // `tickers` attribute, if any. Matching is case-insensitive.
    if (allowedTickers && allowedTickers.length) {
        const allow = {};
        for (let ai = 0; ai < allowedTickers.length; ai++) {
            allow[allowedTickers[ai].toUpperCase()] = true;
        }
        tickers = tickers.filter(t => allow[String(t).toUpperCase()]);
    }
    const n       = pricesRaw.length;
    const m       = tickers.length;
    const hasDivs = !!(dividendsRaw && dividendsRaw.length > 0);

    const dates = new Array(n);
    for (let i = 0; i < n; i++) {
        dates[i] = parseExcelDate(pricesRaw[i].Time);
    }

    const pricesBy  = {};
    const runBy     = {};
    const pSumBy    = {};
    const pSumSqBy  = {};
    const dPrefixBy = {};

    for (let ti = 0; ti < m; ti++) {
        const ticker = tickers[ti];

        const prices = new Float64Array(n);
        for (let i = 0; i < n; i++) {
            const v = pricesRaw[i][ticker];
            prices[i] = (v != null && v > 0) ? v : NaN;
        }
        pricesBy[ticker] = prices;

        const run = new Uint16Array(n);
        run[0] = isNaN(prices[0]) ? 0 : 1;
        for (let i = 1; i < n; i++) {
            run[i] = isNaN(prices[i]) ? 0 : Math.min(run[i - 1] + 1, 65535);
        }
        runBy[ticker] = run;

        const pSum  = new Float64Array(n);
        const pSumS = new Float64Array(n);
        for (let i = 1; i < n; i++) {
            const p0 = prices[i - 1], p1 = prices[i];
            if (!isNaN(p0) && !isNaN(p1) && p0 > 0) {
                const r  = (p1 - p0) / p0;
                pSum[i]  = pSum[i - 1] + r;
                pSumS[i] = pSumS[i - 1] + r * r;
            } else {
                pSum[i]  = pSum[i - 1];
                pSumS[i] = pSumS[i - 1];
            }
        }
        pSumBy[ticker]   = pSum;
        pSumSqBy[ticker] = pSumS;

        const dPrefix = new Float64Array(n + 1);
        if (dividendsRaw) {
            const dLen = dividendsRaw.length;
            for (let i = 0; i < n && i < dLen; i++) {
                const row  = dividendsRaw[i];
                dPrefix[i + 1] = dPrefix[i] + ((row && row[ticker]) ? row[ticker] : 0);
            }
            for (let i = dLen; i < n; i++) {
                dPrefix[i + 1] = dPrefix[i];
            }
        }
        dPrefixBy[ticker] = dPrefix;
    }

    const lastRow       = pricesRaw[n - 1];
    const activeTickers = tickers.filter(t => lastRow[t] != null && lastRow[t] > 0).length;

    return { n, m, tickers, hasDivs, dates, pricesBy, runBy, pSumBy, pSumSqBy, dPrefixBy, activeTickers };
}

function calcVol(idx, ticker, start, end) {
    const count = end - start;
    if (count < 2) return 0;
    const sumR  = idx.pSumBy[ticker][end]   - idx.pSumBy[ticker][start];
    const sumR2 = idx.pSumSqBy[ticker][end] - idx.pSumSqBy[ticker][start];
    const mean  = sumR / count;
    return Math.sqrt(Math.max(0, sumR2 / count - mean * mean)) * 100;
}

function getDivSum(idx, ticker, from, to) {
    const f = Math.max(0, from);
    const t = Math.min(to, idx.n - 1);
    if (f > t) return 0;
    return idx.dPrefixBy[ticker][t + 1] - idx.dPrefixBy[ticker][f];
}

function buildMatrix(idx, settings) {
    const { n, m, tickers, hasDivs, pricesBy, runBy } = idx;
    const { lookbackPeriod: lb, skipWeeks: skip,
            useDividends, useVolFilter, maxVol, useRiskAdj } = settings;
    const startMin = lb + skip;
    const matrix   = new Array(n).fill(null);

    for (let i = startMin; i < n; i++) {
        const scores = [];

        for (let ti = 0; ti < m; ti++) {
            const ticker = tickers[ti];
            const prices = pricesBy[ticker];
            const curP   = prices[i];
            if (isNaN(curP)) continue;

            const pastIdx = i - lb - skip;
            if (pastIdx < 0) continue;
            const pastP = prices[pastIdx];
            if (isNaN(pastP)) continue;

            const volStart   = Math.max(0, pastIdx);
            const windowSize = i - volStart + 1;
            if (runBy[ticker][i] < windowSize) continue;

            const vol = calcVol(idx, ticker, volStart, i);
            if (useVolFilter && vol > maxVol) continue;

            const priceReturn = (curP - pastP) / pastP;
            let   totalReturn = priceReturn;

            if (useDividends && hasDivs) {
                const divStart = pastIdx + 1;
                const divEnd   = skip > 0 ? i - skip : i;
                totalReturn    = priceReturn + getDivSum(idx, ticker, divStart, divEnd) / pastP;
            }

            let momentum = totalReturn;
            if (useRiskAdj && vol > 0) {
                momentum = (totalReturn * 100) / vol;
            }

            scores.push({ ticker, momentum, price: curP, vol, rawRet: totalReturn });
        }

        scores.sort((a, b) => b.momentum - a.momentum);
        matrix[i] = scores;
    }

    return matrix;
}

function buildPortfolio(idx, matrix, settings) {
    const { n, hasDivs, dates, pricesBy } = idx;
    const { lookbackPeriod, skipWeeks, holdingPeriod: holdPer, topN,
            useDividends, useReturnFilter: useRetF,
            minReturn: minRet, maxReturn: maxRet } = settings;
    const useDiv   = useDividends && hasDivs;
    const startIdx = lookbackPeriod + skipWeeks;

    if (startIdx >= n - holdPer) {
        return { error: 'Недостаточно данных для расчёта. Попробуйте уменьшить период расчёта momentum (в месяцах).' };
    }

    const portfolioValues = [];
    const detailedTrades  = [];
    let   cash = 100000;

    for (let i = startIdx; i < n - holdPer; i += holdPer) {
        let allScores = matrix[i];
        if (!allScores || allScores.length === 0) continue;

        if (useRetF) {
            allScores = allScores.filter(s => {
                const rp = s.rawRet * 100;
                return rp >= minRet && rp <= maxRet;
            });
        }

        const selected = allScores.slice(0, topN);
        if (selected.length === 0) continue;

        let periodReturn = 0;
        const stockDetails = [];

        for (let si = 0; si < selected.length; si++) {
            const stock     = selected[si];
            const buyPrice  = stock.price;
            const sellPrice = pricesBy[stock.ticker][i + holdPer];
            if (isNaN(sellPrice) || sellPrice <= 0) continue;

            const prRet = (sellPrice - buyPrice) / buyPrice;
            const stRet = useDiv
                ? prRet + getDivSum(idx, stock.ticker, i + 1, i + holdPer) / buyPrice
                : prRet;

            periodReturn += stRet / selected.length;
            stockDetails.push({
                ticker:    stock.ticker,
                momentum:  stock.momentum,
                buyPrice:  buyPrice.toFixed(2),
                sellPrice: sellPrice.toFixed(2),
                return:    (stRet * 100).toFixed(2),
                weight:    (100 / selected.length).toFixed(1)
            });
        }

        cash *= (1 + periodReturn);
        portfolioValues.push({ date: formatDate(dates[i]), value: cash, return: periodReturn * 100 });
        detailedTrades.push({
            date:        formatDate(dates[i]),
            sellDate:    formatDate(dates[i + holdPer]),
            totalReturn: (periodReturn * 100).toFixed(2),
            stockCount:  selected.length,
            stocks:      stockDetails
        });
    }

    if (portfolioValues.length === 0) {
        return { error: 'Недостаточно данных для расчёта' };
    }

    const lastIdx = n - 1;
    let currentRecommendations = null;
    if (lastIdx >= startIdx && matrix[lastIdx]) {
        let recScores = matrix[lastIdx];
        if (useRetF) {
            recScores = recScores.filter(s => {
                const rp = s.rawRet * 100;
                return rp >= minRet && rp <= maxRet;
            });
        }
        const sel = recScores.slice(0, topN);
        currentRecommendations = {
            date:          formatDate(dates[lastIdx]),
            portfolioSize: sel.length,
            stocks: sel.map((s, ri) => ({
                ticker:     s.ticker,
                price:      s.price.toFixed(2),
                momentum:   (s.momentum * 100).toFixed(2),
                rawReturn:  (s.rawRet * 100).toFixed(2),
                volatility: s.vol.toFixed(2),
                weight:     (100 / topN).toFixed(1),
                rank:       ri + 1
            }))
        };
    }

    const totalReturn  = ((cash - 100000) / 100000) * 100;
    const firstPVDate  = new Date(portfolioValues[0].date);
    const lastPVDate   = new Date(portfolioValues[portfolioValues.length - 1].date);
    const totalYears   = (lastPVDate - firstPVDate) / (1000 * 60 * 60 * 24 * 365.25);
    const annualReturn = totalYears > 0 ? (Math.pow(cash / 100000, 1 / totalYears) - 1) * 100 : 0;

    const periods        = portfolioValues.length;
    const periodsPerYear = 12 / holdPer;
    const avgReturn = portfolioValues.reduce((s, v) => s + v.return, 0) / periods;
    const volatility = Math.sqrt(
        portfolioValues.reduce((s, v) => s + Math.pow(v.return - avgReturn, 2), 0) / periods
    );

    const annualAvg   = avgReturn * periodsPerYear;
    const annualVol   = volatility * Math.sqrt(periodsPerYear);
    const sharpeRatio = annualVol > 0 ? annualAvg / annualVol : 0;

    const dsR = portfolioValues.filter(v => v.return < avgReturn).map(v => v.return);
    const downVol = Math.sqrt(
        dsR.reduce((s, r) => s + Math.pow(r - avgReturn, 2), 0) / periods
    );
    const annualDVol   = downVol * Math.sqrt(periodsPerYear);
    const sortinoRatio = annualDVol > 0 ? annualAvg / annualDVol : sharpeRatio;

    let peak = portfolioValues[0].value, maxDrawdown = 0;
    for (let vi = 0; vi < portfolioValues.length; vi++) {
        const v = portfolioValues[vi];
        if (v.value > peak) peak = v.value;
        const dd = ((v.value - peak) / peak) * 100;
        if (dd < maxDrawdown) maxDrawdown = dd;
    }

    return {
        portfolioValues,
        detailedTrades,
        currentRecommendations,
        metrics: {
            totalReturn:  totalReturn.toFixed(2),
            annualReturn: annualReturn.toFixed(2),
            avgReturn:    avgReturn.toFixed(2),
            volatility:   volatility.toFixed(2),
            sharpeRatio:  sharpeRatio.toFixed(2),
            sortinoRatio: sortinoRatio.toFixed(2),
            maxDrawdown:  maxDrawdown.toFixed(2),
            trades:       detailedTrades.length,
            years:        totalYears.toFixed(1)
        },
        tipMetrics: { sharpeRatio, sortinoRatio, maxDrawdown, annualReturn }
    };
}

function getTips(tipData, s) {
    const tips = [];
    if (tipData.sharpeRatio > 1)
        tips.push('Отличный коэффициент Шарпа! Стратегия показывает хорошее соотношение доходности и риска.');
    if (tipData.sharpeRatio <= 0.5)
        tips.push('Низкий коэффициент Шарпа. Попробуйте увеличить период расчета momentum или изменить количество акций.');
    if (tipData.sortinoRatio > tipData.sharpeRatio * 1.3)
        tips.push('Коэффициент Сортино значительно выше Шарпа — стратегия хорошо защищена от нисходящих рисков.');
    if (Math.abs(tipData.maxDrawdown) > 30)
        tips.push('Высокая просадка (' + tipData.maxDrawdown.toFixed(2) + '%). Рассмотрите увеличение диверсификации или фильтр волатильности.');
    if (tipData.annualReturn > 15)
        tips.push('Годовая доходность ' + tipData.annualReturn.toFixed(2) + '% превышает исторический рост рынка!');
    if (s.lookbackPeriod < 6)
        tips.push('Короткий период расчета может привести к высокой волатильности. Попробуйте 6–12 месяцев.');
    if (s.topN > 20)
        tips.push('Большое количество акций может снизить эффект momentum. Оптимум — 10–15 акций.');
    if (s.useVolFilter)
        tips.push('Фильтр волатильности активен — исключаются акции с месячной волатильностью выше ' + s.maxVol + '%.');
    if (s.useRiskAdj)
        tips.push('Риск-корректированный momentum учитывает волатильность при выборе акций.');
    if (s.useReturnFilter)
        tips.push('Фильтр границ доходности активен: от ' + s.minReturn + '% до ' + s.maxReturn + '%.');
    return tips;
}


// ─── Components ────────────────────────────────────────────────────────────────

// ─── Locked controls & "full version" hint ────────────────────────────────────
// Everything below is used only for controls locked via lock_* shortcode
// attributes. Unlocked controls render exactly as before.

const LockHintContext = createContext(null);
const HINT_ID   = 'ms-lock-hint';
const HINT_TEXT = 'Этот параметр доступен в полной версии.';
const LOCK_ARIA = 'Доступно в полной версии';

// One hint for the whole screener: { anchor, mode: 'hover' | 'pinned', kb }.
function useLockHint() {
    const [st, setSt] = useState(null);
    const stRef = useRef(null);
    const timer = useRef(0);
    stRef.current = st;

    const close = useCallback(function(focusAnchor) {
        clearTimeout(timer.current);
        const cur = stRef.current;
        setSt(null);
        if (focusAnchor && cur && cur.anchor && document.contains(cur.anchor)) cur.anchor.focus();
    }, []);
    // Click on a lock icon or a locked toggle: open, or close if already pinned here.
    const toggle = useCallback(function(anchor, kb) {
        clearTimeout(timer.current);
        const cur = stRef.current;
        if (cur && cur.anchor === anchor && cur.mode === 'pinned') { setSt(null); return; }
        setSt({ anchor: anchor, mode: 'pinned', kb: !!kb });
    }, []);
    // Click or drag on a locked slider: open (never closes).
    const pin = useCallback(function(anchor, kb) {
        clearTimeout(timer.current);
        const cur = stRef.current;
        if (cur && cur.anchor === anchor && cur.mode === 'pinned' && !kb) return;
        setSt({ anchor: anchor, mode: 'pinned', kb: !!kb });
    }, []);
    // Mouse hover on a lock icon.
    const hoverOpen = useCallback(function(anchor) {
        clearTimeout(timer.current);
        const cur = stRef.current;
        if (cur && cur.anchor === anchor) return;
        setSt({ anchor: anchor, mode: 'hover', kb: false });
    }, []);
    const hoverLeave = useCallback(function() {
        const cur = stRef.current;
        if (!cur || cur.mode !== 'hover') return;
        clearTimeout(timer.current);
        timer.current = setTimeout(function() {
            setSt(function(p) { return (p && p.mode === 'hover') ? null : p; });
        }, 200);
    }, []);
    const cancelClose = useCallback(function() { clearTimeout(timer.current); }, []);
    useEffect(function() { return function() { clearTimeout(timer.current); }; }, []);

    const api = useMemo(function() {
        return { anchor: st ? st.anchor : null, close, toggle, pin, hoverOpen, hoverLeave, cancelClose };
    }, [st, close, toggle, pin, hoverOpen, hoverLeave, cancelClose]);
    return [api, st];
}

function hintAria(hint, el) {
    const open = !!(hint && el && hint.anchor === el);
    return { 'aria-haspopup': 'dialog', 'aria-expanded': open ? 'true' : 'false', 'aria-controls': open ? HINT_ID : undefined };
}

// Scroll to the CTA block and briefly highlight its border.
function goToAccessBlock(el, viaKeyboard) {
    const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const r = el.getBoundingClientRect();
    const inView = r.top >= 0 && r.bottom <= window.innerHeight;
    const flash = function() {
        el.classList.remove('ms-cta-highlight');
        void el.offsetWidth; // restart the animation
        el.classList.add('ms-cta-highlight');
        clearTimeout(el.__msHighlight);
        el.__msHighlight = setTimeout(function() { el.classList.remove('ms-cta-highlight'); }, 1200);
    };
    if (inView || reduce) {
        if (!inView) el.scrollIntoView({ block: 'center' });
        flash();
    } else {
        let done = false;
        const once = function() { if (done) return; done = true; window.removeEventListener('scrollend', once); flash(); };
        window.addEventListener('scrollend', once);
        setTimeout(once, 800); // browsers without scrollend
        el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    if (viaKeyboard) {
        if (!el.hasAttribute('tabindex')) el.setAttribute('tabindex', '-1');
        el.focus({ preventScroll: true });
    }
}

function LockHintPopover({ hint, st, accessAnchor, accessUrl }) {
    const ref     = useRef(null);
    const linkRef = useRef(null);
    const [pos, setPos] = useState(null);
    const anchor = st ? st.anchor : null;

    const place = useCallback(function() {
        const pop = ref.current;
        if (!pop || !anchor || !document.contains(anchor)) return;
        const a    = anchor.getBoundingClientRect();
        const vw   = document.documentElement.clientWidth;
        const w    = pop.offsetWidth, h = pop.offsetHeight;
        const gap  = 10, edge = 8;
        let side = 'top', top = a.top - h - gap;
        if (top < edge) { side = 'bottom'; top = a.bottom + gap; }
        const center = a.left + a.width / 2;
        const left   = Math.max(edge, Math.min(center - w / 2, vw - w - edge));
        const arrow  = Math.max(14, Math.min(w - 14, center - left));
        setPos({ top: top, left: left, side: side, arrow: arrow });
    }, [anchor]);

    useLayoutEffect(function() {
        if (anchor) place(); else setPos(null);
    }, [anchor, place]);

    useEffect(function() {
        if (!anchor) return;
        let raf = 0;
        const onMove = function() { cancelAnimationFrame(raf); raf = requestAnimationFrame(place); };
        const onDown = function(e) {
            const t = e.target;
            if ((ref.current && ref.current.contains(t)) || anchor.contains(t)) return;
            hint.close(false);
        };
        const onKey = function(e) {
            if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); hint.close(true); }
        };
        window.addEventListener('scroll', onMove, true);
        window.addEventListener('resize', onMove);
        document.addEventListener('pointerdown', onDown, true);
        document.addEventListener('keydown', onKey);
        return function() {
            cancelAnimationFrame(raf);
            window.removeEventListener('scroll', onMove, true);
            window.removeEventListener('resize', onMove);
            document.removeEventListener('pointerdown', onDown, true);
            document.removeEventListener('keydown', onKey);
        };
    }, [anchor, place, hint.close]);

    // Opened from the keyboard: move focus to the link inside the hint.
    useEffect(function() {
        if (anchor && st.kb && pos && linkRef.current) linkRef.current.focus({ preventScroll: true });
    }, [anchor, st && st.kb, !!pos]);

    if (!anchor) return null;

    const target = accessAnchor ? document.getElementById(accessAnchor) : null;
    const href   = target ? '#' + accessAnchor : accessUrl;
    const style  = pos
        ? { top: pos.top + 'px', left: pos.left + 'px', '--ms-hint-arrow': pos.arrow + 'px' }
        : { top: '0px', left: '0px', visibility: 'hidden' };

    const onLinkClick = function(e) {
        const el = accessAnchor ? document.getElementById(accessAnchor) : null;
        hint.close(false);
        if (!el) return; // no CTA block on the page: follow the purchase link
        e.preventDefault();
        goToAccessBlock(el, e.detail === 0);
    };
    // Tab out of the hint: close it and continue from the control that opened it.
    const onHintKey = function(e) {
        if (e.key === 'Tab') { hint.close(false); if (document.contains(anchor)) anchor.focus(); }
    };

    return ReactDOM.createPortal(html`
        <div id=${HINT_ID} ref=${ref} role="dialog" aria-label=${LOCK_ARIA}
             className=${'ms-hint ms-hint-' + (pos ? pos.side : 'top')} style=${style}
             onPointerEnter=${hint.cancelClose}
             onPointerLeave=${function(e) { if (e.pointerType === 'mouse') hint.hoverLeave(); }}
             onKeyDown=${onHintKey}>
            <p className="ms-hint-text">${HINT_TEXT}</p>
            <a ref=${linkRef} className="ms-hint-link" href=${href} onClick=${onLinkClick}>Открыть доступ →</a>
        </div>
    `, document.body);
}

function LockBadge() {
    const hint = useContext(LockHintContext);
    const ref  = useRef(null);
    return html`
        <button type="button" ref=${ref} className="ms-lock-badge" aria-label=${LOCK_ARIA}
                ...${hintAria(hint, ref.current)}
                onPointerEnter=${function(e) { if (e.pointerType === 'mouse') hint.hoverOpen(e.currentTarget); }}
                onPointerLeave=${function(e) { if (e.pointerType === 'mouse') hint.hoverLeave(); }}
                onClick=${function(e) { e.preventDefault(); e.stopPropagation(); hint.toggle(e.currentTarget, e.detail === 0); }}>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"
                 stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
            </svg>
        </button>
    `;
}

// A locked range input: shows its value but does not move. A transparent
// button on top opens the hint on click, on a drag attempt and from the keyboard.
function LockedRange({ id, label, value, min, max, step }) {
    const hint  = useContext(LockHintContext);
    const ref   = useRef(null);
    const touch = useRef(null);
    return html`
        <div className="ms-range-locked">
            <input type="range" id=${id} min=${min} max=${max} step=${step || 1} value=${value}
                   disabled=${true} tabIndex=${-1} aria-hidden="true" />
            <button type="button" ref=${ref} className="ms-range-lock"
                    aria-label=${label ? label + ': ' + value + ', доступно в полной версии' : LOCK_ARIA}
                    ...${hintAria(hint, ref.current)}
                    onPointerDown=${function(e) {
                        if (e.pointerType === 'mouse') { e.preventDefault(); hint.pin(e.currentTarget, false); }
                        else touch.current = { x: e.clientX, y: e.clientY };
                    }}
                    onPointerUp=${function(e) {
                        const t0 = touch.current; touch.current = null;
                        if (!t0 || e.pointerType === 'mouse') return;
                        const dx = Math.abs(e.clientX - t0.x), dy = Math.abs(e.clientY - t0.y);
                        if (dx > 8 && dx > dy) hint.pin(e.currentTarget, false);
                    }}
                    onClick=${function(e) { hint.pin(e.currentTarget, e.detail === 0); }}></button>
        </div>
    `;
}

function LockedToggle({ cls, value, label }) {
    const hint = useContext(LockHintContext);
    const ref  = useRef(null);
    return html`
        <button type="button" ref=${ref} className=${cls}
                aria-label=${label ? label + ': доступно в полной версии' : LOCK_ARIA}
                ...${hintAria(hint, ref.current)}
                onClick=${function(e) { hint.toggle(e.currentTarget, e.detail === 0); }}>
            ${value ? '🔒 Включено' : '🔒 В полной версии'}
        </button>
    `;
}

function Slider({ id, label, value, min, max, step, unit, desc, onChange, locked }) {
    return html`
        <div className=${'ms-control-group' + (locked ? ' ms-control-locked' : '')}>
            <label htmlFor=${id}>${label} ${locked && html`<${LockBadge} />`}</label>
            ${locked
                ? html`<${LockedRange} id=${id} label=${label} value=${value} min=${min} max=${max} step=${step} />`
                : html`<input type="range" id=${id} min=${min} max=${max} step=${step || 1}
                              value=${value}
                              onInput=${function(e) { onChange(parseInt(e.target.value)); }} />`}
            <span className="ms-control-value">${value} ${unit}</span>
            ${desc && html`<p className="ms-control-desc">${desc}</p>`}
        </div>
    `;
}

function Toggle({ value, onChange, locked, small, label }) {
    const base = small ? 'ms-toggle-small' : 'ms-toggle';
    const cls  = base + (value ? ' active' : '') + (locked ? ' ms-locked' : '');
    if (locked) return html`<${LockedToggle} cls=${cls} value=${value} label=${label} />`;
    return html`
        <button className=${cls}
                onClick=${function() { onChange(!value); }}>
            ${small ? (value ? 'ВКЛ' : 'ВЫКЛ') : (value ? 'Включено' : 'Выключено')}
        </button>
    `;
}

function EquityChart({ pvs }) {
    const ref      = useRef(null);
    const chartRef = useRef(null);

    useEffect(function() {
        chartRef.current = new Chart(ref.current.getContext('2d'), {
            type: 'line',
            data: {
                labels: [],
                datasets: [{
                    label:           'Стоимость портфеля (руб)',
                    data:            [],
                    borderColor:     '#557C4B',
                    backgroundColor: 'rgba(85,124,75,0.1)',
                    fill:            true,
                    tension:         0.1,
                    pointRadius:     2
                }]
            },
            options: {
                responsive: true,
                animation:  false,
                plugins: { legend: { position: 'top' } },
                scales:  { y: { beginAtZero: false } }
            }
        });
        return function() { if (chartRef.current) chartRef.current.destroy(); };
    }, []);

    useEffect(function() {
        if (!chartRef.current) return;
        chartRef.current.data.labels                  = pvs.map(function(v) { return v.date; });
        chartRef.current.data.datasets[0].data        = pvs.map(function(v) { return v.value; });
        chartRef.current.update('none');
    }, [pvs]);

    return html`<canvas ref=${ref}></canvas>`;
}

function ReturnsChart({ pvs }) {
    const ref      = useRef(null);
    const chartRef = useRef(null);

    useEffect(function() {
        chartRef.current = new Chart(ref.current.getContext('2d'), {
            type: 'bar',
            data: {
                labels: [],
                datasets: [{
                    label:           'Доходность периода (%)',
                    data:            [],
                    backgroundColor: []
                }]
            },
            options: {
                responsive: true,
                animation:  false,
                plugins: { legend: { position: 'top' } }
            }
        });
        return function() { if (chartRef.current) chartRef.current.destroy(); };
    }, []);

    useEffect(function() {
        if (!chartRef.current) return;
        const recent = pvs.slice(-50);
        chartRef.current.data.labels                          = recent.map(function(v) { return v.date; });
        chartRef.current.data.datasets[0].data                = recent.map(function(v) { return v.return; });
        chartRef.current.data.datasets[0].backgroundColor     = recent.map(function(v) {
            return v.return >= 0 ? 'rgba(85,124,75,0.7)' : 'rgba(227,45,67,0.7)';
        });
        chartRef.current.update('none');
    }, [pvs]);

    return html`<canvas ref=${ref}></canvas>`;
}

function MomentumApp() {
    const el = document.getElementById('momentum-screener-root');
    const d  = el.dataset;
    const defaults = {
        lookback: dsInt(d.lookback, 13, 1, 24),
        holding:  dsInt(d.holding,   4, 1, 6),
        topn:     dsInt(d.topn,     10, 5, 30)
    };
    const allowedTickers = String(el.dataset.tickers || '')
        .split(',')
        .map(function(t) { return t.trim().toUpperCase(); })
        .filter(Boolean);
    const locks = {
        lookback:  el.dataset.lockLookback  === '1',
        holding:   el.dataset.lockHolding   === '1',
        topn:      el.dataset.lockTopn      === '1',
        dividends: el.dataset.lockDividends === '1',
        skip:      el.dataset.lockSkip      === '1',
        vol:       el.dataset.lockVol       === '1',
        riskadj:   el.dataset.lockRiskadj   === '1',
        ret:       el.dataset.lockReturn    === '1'
    };
    // Locked screener: results come from the server (the page has no raw data),
    // locked parameters are enforced there from the signed token.
    const lockToken    = el.dataset.lockToken || '';
    const serverMode   = !!lockToken;
    const ajaxUrl      = el.dataset.ajaxUrl || '';
    const accessAnchor = el.dataset.accessAnchor || '';
    const accessUrl    = el.dataset.accessUrl || '#';
    const anyLock      = Object.keys(locks).some(function(k) { return locks[k]; });
    const [hint, hintSt] = useLockHint();

    const [s, setS]           = useState({
        lookbackPeriod:  defaults.lookback,
        holdingPeriod:   defaults.holding,
        topN:            defaults.topn,
        skipWeeks:       dsBool(d.skip, true) ? 1 : 0,
        useDividends:    dsBool(d.dividends, true),
        useVolFilter:    dsBool(d.volfilter, false),
        maxVol:          dsInt(d.maxvol, 50, 20, 100),
        useRiskAdj:      dsBool(d.riskadj, false),
        useReturnFilter: dsBool(d.returnfilter, false),
        minReturn:       dsInt(d.minreturn, 30, -50, 100),
        maxReturn:       dsInt(d.maxreturn, 160, 50, 300)
    });
    const [openIdx, setOpenIdx] = useState(null);
    const upd = useCallback(function(k, v) { setS(function(p) { return Object.assign({}, p, { [k]: v }); }); }, []);

    // Indexes built once from window.__momentumData__
    const idx = useMemo(function() {
        if (serverMode) return null;
        try {
            var d = window.__momentumData__;
            if (!d || !d.prices || !d.prices.length) return null;
            return buildIndexes(d.prices, d.dividends || null, allowedTickers);
        } catch (e) {
            console.error('[MomentumApp] buildIndexes error:', e);
            return { _error: e.message || String(e) };
        }
    }, []);

    // Phase 1: recompute matrix when heavy params change
    const matrix = useMemo(function() {
        if (!idx || idx._error) return null;
        try {
            return buildMatrix(idx, s);
        } catch (e) {
            console.error('[MomentumApp] buildMatrix error:', e);
            return null;
        }
    }, [idx, s.lookbackPeriod, s.skipWeeks, s.useDividends, s.useVolFilter, s.maxVol, s.useRiskAdj]);

    // Phase 2: build portfolio from matrix (cheap)
    const localResult = useMemo(function() {
        if (!idx || idx._error || !matrix) return null;
        try {
            return buildPortfolio(idx, matrix, s);
        } catch (e) {
            console.error('[MomentumApp] buildPortfolio error:', e);
            return { error: 'Ошибка расчёта: ' + (e.message || String(e)) };
        }
    }, [idx, matrix, s.holdingPeriod, s.topN, s.useReturnFilter, s.minReturn, s.maxReturn]);

    // Server mode: ask the server to compute with the current settings
    // (debounced while a slider is dragged; stale answers are dropped).
    const [remote, setRemote] = useState(null);
    const [busy, setBusy]     = useState(false);
    const reqId     = useRef(0);
    const firstCall = useRef(true);
    useEffect(function() {
        if (!serverMode) return;
        const id    = ++reqId.current;
        const delay = firstCall.current ? 0 : 250;
        firstCall.current = false;
        const t = setTimeout(function() {
            setBusy(true);
            const body = new URLSearchParams();
            body.set('action', 'momentum_month_backtest');
            body.set('token', lockToken);
            body.set('settings', JSON.stringify(s));
            fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
                .then(function(r) { return r.json(); })
                .then(function(j) {
                    if (id !== reqId.current) return;
                    setBusy(false);
                    if (j && j.success && j.data) setRemote({ stats: j.data.stats, result: j.data.result });
                    else setRemote({ error: (j && j.data && j.data.message) || 'Ошибка расчёта на сервере.' });
                })
                .catch(function(e) {
                    if (id !== reqId.current) return;
                    console.error('[MomentumApp] server backtest error:', e);
                    setBusy(false);
                    setRemote({ error: 'Не удалось получить расчёт с сервера. Обновите страницу.' });
                });
        }, delay);
        return function() { clearTimeout(t); };
    }, [serverMode, s]);

    let stats, result;
    if (serverMode) {
        if (!remote) return html`<div className="ms-loading"><div className="ms-spinner"></div><p>Расчёт...</p></div>`;
        if (remote.error) return html`<div className="ms-error"><p>${remote.error}</p></div>`;
        stats  = remote.stats;
        result = remote.result;
    } else {
        if (!idx) {
            var noData = window.__momentumData__;
            if (!noData || !noData.prices) {
                return html`<div className="ms-error"><p>Excel файл не настроен или не содержит данных. Перейдите в пункт меню Momentum Month в админке.</p></div>`;
            }
            return html`<div className="ms-error"><p>Ошибка инициализации данных. Подробности в консоли браузера.</p></div>`;
        }
        if (idx._error) return html`<div className="ms-error"><p>Ошибка загрузки данных: ${idx._error}</p></div>`;
        if (idx.m === 0 && allowedTickers.length) {
            return html`<div className="ms-error"><p>Ни один из тикеров, указанных в атрибуте <code>tickers</code>, не найден в таблице. Проверьте написание тикеров.</p></div>`;
        }
        stats  = { n: idx.n, m: idx.m, activeTickers: idx.activeTickers };
        result = localResult;
    }
    if (!result) return html`<div className="ms-loading"><div className="ms-spinner"></div><p>Расчёт...</p></div>`;
    if (result.error) return html`<div className="ms-error"><p>${result.error}</p></div>`;

    const { portfolioValues, detailedTrades, currentRecommendations, metrics, tipMetrics } = result;
    const tips = getTips(tipMetrics, s);

    return html`
        <${LockHintContext.Provider} value=${hint}>

            <div className="ms-header">
                <p className="ms-subtitle">Российский рынок акций</p>
                <div className="ms-stats">
                    ${stats.n} месяцев • ${stats.m} тикеров (сейчас торгуется ${stats.activeTickers})
                </div>
            </div>

            <div className="ms-controls">
                <${Slider} id="ms-lookback"
                    label="Период расчета momentum (мес)"
                    value=${s.lookbackPeriod} min=${1} max=${24}
                    unit="мес"
                    desc="За какой период считаем доходность для ранжирования акций"
                    onChange=${function(v) { upd('lookbackPeriod', v); }}
                    locked=${locks.lookback} />
                <${Slider} id="ms-holding"
                    label="Период удержания (мес)"
                    value=${s.holdingPeriod} min=${1} max=${6}
                    unit="мес"
                    desc="Как долго держим позиции перед ребалансировкой"
                    onChange=${function(v) { upd('holdingPeriod', v); }}
                    locked=${locks.holding} />
                <${Slider} id="ms-topn"
                    label="Количество акций в портфеле"
                    value=${s.topN} min=${5} max=${30}
                    unit="акций"
                    desc="Топ N акций с наибольшим momentum"
                    onChange=${function(v) { upd('topN', v); }}
                    locked=${locks.topn} />
            </div>

            <div className="ms-options">
                <div className="ms-option-row">

                    <div className=${'ms-option' + (locks.dividends ? ' ms-option-locked' : '')}>
                        <div className="ms-option-header">
                            <div>
                                <h4>Учет дивидендов ${locks.dividends && html`<${LockBadge} />`}</h4>
                                <p>${s.useDividends
                                    ? 'Полная доходность: рост цены + дивиденды'
                                    : 'Только рост цены (без дивидендов)'}</p>
                            </div>
                            <${Toggle} value=${s.useDividends} label="Учет дивидендов"
                                onChange=${function(v) { upd('useDividends', v); }}
                                locked=${locks.dividends} />
                        </div>
                    </div>

                    <div className=${'ms-option' + (locks.skip ? ' ms-option-locked' : '')}>
                        <div className="ms-option-header">
                            <div>
                                <h4>Фильтр последнего месяца (Reversal Effect) ${locks.skip && html`<${LockBadge} />`}</h4>
                                <p>Исключаем последний месяц из расчета momentum</p>
                            </div>
                            <${Toggle} value=${s.skipWeeks > 0} label="Фильтр последнего месяца"
                                onChange=${function(v) { upd('skipWeeks', v ? 1 : 0); }}
                                locked=${locks.skip} />
                        </div>
                    </div>

                </div>
                <div className="ms-option-row">

                    <div className=${'ms-option ms-option-advanced' + (locks.vol ? ' ms-option-locked' : '')}>
                        <div className="ms-option-header">
                            <h4>Фильтр волатильности ${locks.vol && html`<${LockBadge} />`}</h4>
                            <${Toggle} value=${s.useVolFilter} label="Фильтр волатильности"
                                onChange=${function(v) { upd('useVolFilter', v); }}
                                locked=${locks.vol} />
                        </div>
                        ${s.useVolFilter && html`
                            <div className="ms-option-body">
                                <label>Макс. волатильность: <span>${s.maxVol}</span>%</label>
                                ${locks.vol
                                    ? html`<${LockedRange} label="Макс. волатильность" value=${s.maxVol} min=${20} max=${100} step=${1} />`
                                    : html`<input type="range" min=${20} max=${100} step=${1} value=${s.maxVol}
                                        onInput=${function(e) { upd('maxVol', parseInt(e.target.value)); }} />`}
                                <p>Исключает акции с волатильностью выше порога</p>
                            </div>
                        `}
                        <div className=${'ms-option-sub' + (locks.riskadj ? ' ms-option-locked' : '')}>
                            <span>Риск-корректированный momentum ${locks.riskadj && html`<${LockBadge} />`}</span>
                            <${Toggle} value=${s.useRiskAdj} label="Риск-корректированный momentum"
                                onChange=${function(v) { upd('useRiskAdj', v); }}
                                locked=${locks.riskadj} small=${true} />
                        </div>
                    </div>

                    <div className=${'ms-option ms-option-advanced' + (locks.ret ? ' ms-option-locked' : '')}>
                        <div className="ms-option-header">
                            <h4>Фильтр границ доходности ${locks.ret && html`<${LockBadge} />`}</h4>
                            <${Toggle} value=${s.useReturnFilter} label="Фильтр границ доходности"
                                onChange=${function(v) { upd('useReturnFilter', v); }}
                                locked=${locks.ret} />
                        </div>
                        ${s.useReturnFilter && html`
                            <div className="ms-option-body">
                                <label>Мин. доходность: <span>${s.minReturn}</span>%</label>
                                ${locks.ret
                                    ? html`<${LockedRange} label="Мин. доходность" value=${s.minReturn} min=${-50} max=${100} step=${5} />`
                                    : html`<input type="range" min=${-50} max=${100} step=${5} value=${s.minReturn}
                                        onInput=${function(e) { upd('minReturn', parseInt(e.target.value)); }} />`}
                                <label style=${{marginTop: '8px'}}>Макс. доходность: <span>${s.maxReturn}</span>%</label>
                                ${locks.ret
                                    ? html`<${LockedRange} label="Макс. доходность" value=${s.maxReturn} min=${50} max=${300} step=${10} />`
                                    : html`<input type="range" min=${50} max=${300} step=${10} value=${s.maxReturn}
                                        onInput=${function(e) { upd('maxReturn', parseInt(e.target.value)); }} />`}
                                <p>Исключает акции за пределами доходности. Оптимум: от +30% до 160%.</p>
                            </div>
                        `}
                    </div>

                </div>
            </div>

            <div className=${'ms-metrics' + (busy ? ' ms-busy' : '')}>
                <div className="ms-metric ms-metric-primary">
                    <span className="ms-metric-label">Общая доходность</span>
                    <span className="ms-metric-value">${metrics.totalReturn}%</span>
                </div>
                <div className="ms-metric ms-metric-primary">
                    <span className="ms-metric-label">Годовая доходность</span>
                    <span className="ms-metric-value">${metrics.annualReturn}%</span>
                </div>
                <div className="ms-metric ms-metric-primary">
                    <span className="ms-metric-label">Коэф. Шарпа</span>
                    <span className="ms-metric-value">${metrics.sharpeRatio}</span>
                </div>
                <div className="ms-metric ms-metric-primary">
                    <span className="ms-metric-label">Коэф. Сортино</span>
                    <span className="ms-metric-value">${metrics.sortinoRatio}</span>
                </div>
                <div className="ms-metric ms-metric-primary">
                    <span className="ms-metric-label">Макс. просадка</span>
                    <span className="ms-metric-value">${metrics.maxDrawdown}%</span>
                </div>
            </div>

            <div className="ms-metrics-secondary">
                <div className="ms-metric">
                    <span className="ms-metric-label">Средняя доходность периода</span>
                    <span className="ms-metric-value">${metrics.avgReturn}%</span>
                </div>
                <div className="ms-metric">
                    <span className="ms-metric-label">Волатильность</span>
                    <span className="ms-metric-value">${metrics.volatility}%</span>
                </div>
                <div className="ms-metric">
                    <span className="ms-metric-label">Количество сделок</span>
                    <span className="ms-metric-value">${metrics.trades} за ${metrics.years} лет</span>
                </div>
            </div>

            <div className="ms-charts">
                <div className="ms-chart-container">
                    <h3>Кривая капитала</h3>
                    <${EquityChart} pvs=${portfolioValues} />
                </div>
                <div className="ms-chart-container">
                    <h3>Распределение доходности периодов</h3>
                    <${ReturnsChart} pvs=${portfolioValues} />
                </div>
            </div>

            ${currentRecommendations && html`
                <div className="ms-recommendations">
                    <div className="ms-recommendations-header">
                        <div>
                            <h3>Текущие рекомендации</h3>
                            <p>Акции для покупки на ${currentRecommendations.date}</p>
                        </div>
                        <div className="ms-recommendations-info">
                            <div>
                                <span className="ms-label">Размер портфеля</span>
                                <span className="ms-value">${currentRecommendations.portfolioSize}</span>
                            </div>
                        </div>
                    </div>
                    <div className="ms-stocks-grid">
                        ${currentRecommendations.stocks.map(function(stock) {
                            return html`
                                <div key=${stock.ticker} className="ms-stock-card">
                                    <div className="ms-stock-header">
                                        <div>
                                            <span className="ms-stock-ticker">${stock.ticker}</span>
                                            <span className="ms-stock-weight">Вес: ${stock.weight}%</span>
                                        </div>
                                        <div className="ms-stock-price">${stock.price} руб</div>
                                    </div>
                                    <div className="ms-stock-details">
                                        <div className="ms-stock-row">
                                            <span>Доходность:</span>
                                            <span className="ms-positive">${stock.rawReturn}%</span>
                                        </div>
                                        <div className="ms-stock-row">
                                            <span>${s.useRiskAdj ? 'Риск-скор:' : 'Momentum:'}</span>
                                            <span className="ms-blue">${s.useRiskAdj ? stock.momentum : stock.momentum + '%'}</span>
                                        </div>
                                        <div className="ms-stock-row">
                                            <span>Волатильность:</span>
                                            <span className=${parseFloat(stock.volatility) > 40 ? 'high-vol' : ''}>${stock.volatility}%</span>
                                        </div>
                                    </div>
                                    <div className="ms-stock-rank">
                                        <span>Ранг</span>
                                        <strong>#${stock.rank}</strong>
                                    </div>
                                </div>
                            `;
                        })}
                    </div>
                    <div className="ms-recommendations-tip">
                        <p>Совет: Распределите капитал равными долями между всеми акциями.</p>
                    </div>
                </div>
            `}

            <div className="ms-history">
                <h3>История сделок</h3>
                <p className="ms-history-desc">Кликните на период, чтобы увидеть детали по каждой акции</p>
                <table className="ms-history-table">
                    <thead>
                        <tr>
                            <th>Дата покупки</th>
                            <th>Дата продажи</th>
                            <th>Акций</th>
                            <th>Доходность</th>
                            <th>Детали</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${detailedTrades.map(function(trade, ti) {
                            const isOpen = openIdx === ti;
                            const retCls = parseFloat(trade.totalReturn) >= 0 ? 'ms-positive' : 'ms-negative';
                            return html`
                                <${Fragment} key=${ti}>
                                    <tr className="ms-history-row"
                                        onClick=${function() { setOpenIdx(isOpen ? null : ti); }}>
                                        <td>${trade.date}</td>
                                        <td>${trade.sellDate}</td>
                                        <td>${trade.stockCount}</td>
                                        <td className=${retCls}>${trade.totalReturn}%</td>
                                        <td>
                                            <button className="ms-details-btn"
                                                onClick=${function(e) { e.stopPropagation(); setOpenIdx(isOpen ? null : ti); }}>
                                                ${isOpen ? 'Скрыть' : 'Показать'}
                                            </button>
                                        </td>
                                    </tr>
                                    ${isOpen && html`
                                        <tr className="ms-history-details">
                                            <td colSpan=${5}>
                                                <div className="ms-details-grid">
                                                    ${trade.stocks.map(function(st, si) {
                                                        const sCls = parseFloat(st.return) >= 0 ? 'ms-positive' : 'ms-negative';
                                                        return html`
                                                            <div key=${si} className="ms-detail-card">
                                                                <div className="ms-detail-header">
                                                                    <span className="ms-detail-ticker">${st.ticker}</span>
                                                                    <span className=${sCls}>${st.return}%</span>
                                                                </div>
                                                                <div className="ms-detail-body">
                                                                    <div>Покупка: ${st.buyPrice} руб</div>
                                                                    <div>Продажа: ${st.sellPrice} руб</div>
                                                                    <div>Вес: ${st.weight}%</div>
                                                                    <div>Momentum: ${(st.momentum * 100).toFixed(2)}%</div>
                                                                </div>
                                                            </div>
                                                        `;
                                                    })}
                                                </div>
                                            </td>
                                        </tr>
                                    `}
                                <//>
                            `;
                        })}
                    </tbody>
                </table>
            </div>

            ${tips.length > 0 && html`
                <div className="ms-tips">
                    <h3>Рекомендации</h3>
                    ${tips.map(function(tip, ti) {
                        return html`<p key=${ti}>${tip}</p>`;
                    })}
                </div>
            `}

            ${anyLock && html`<${LockHintPopover} hint=${hint} st=${hintSt}
                accessAnchor=${accessAnchor} accessUrl=${accessUrl} />`}

        <//>
    `;
}

// ─── Mount ─────────────────────────────────────────────────────────────────────────────

function momentumMount() {
    try {
        var el = document.getElementById('momentum-screener-root');
        if (!el) return;
        // Always mount — MomentumApp handles the no-data error state itself
        ReactDOM.createRoot(el).render(createElement(MomentumApp, null));
    } catch (e) {
        console.error('[MomentumApp] mount error:', e);
        var root = document.getElementById('momentum-screener-root');
        if (root) root.innerHTML = '<div class="ms-error"><p>Ошибка инициализации: ' + (e.message || String(e)) + '</p></div>';
    }
}

// WP footer scripts run before DOMContentLoaded fires in most setups,
// but use readyState as a safety net in case the event already fired.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', momentumMount);
} else {
    momentumMount();
}

})();
