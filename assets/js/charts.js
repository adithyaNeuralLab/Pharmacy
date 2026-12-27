/**
 * Pharmacia DBMS — Pure-SVG Reusable Chart Helper (Zero External Libraries / Zero CDN)
 * Supports: line, bar (vertical & horizontal), donut, and hour-of-day heatmap.
 * Dark-mode aware (auto-redraws on theme toggle), responsive via SVG viewBox, with accessible tooltips.
 */
(function (global) {
  'use strict';

  const SVG_NS = 'http://www.w3.org/2000/svg';
  const registry = [];
  let tooltipEl = null;

  const PALETTE = [
    '#0f766e', '#2563eb', '#d97706', '#dc2626', '#7c3aed',
    '#0891b2', '#16a34a', '#ea580c', '#db2777', '#4f46e5'
  ];

  function cssVar(name, fallback) {
    try {
      const v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
      return v || fallback;
    } catch (e) {
      return fallback;
    }
  }

  function themeColors() {
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    return {
      isDark,
      text: cssVar('--text-primary', isDark ? '#f1f5f9' : '#0f172a'),
      muted: cssVar('--text-muted', isDark ? '#94a3b8' : '#64748b'),
      border: cssVar('--border-color', isDark ? '#334155' : '#e2e8f0'),
      accent: cssVar('--accent', isDark ? '#14b8a6' : '#0f766e'),
      surface: cssVar('--bg-surface', isDark ? '#1e293b' : '#ffffff'),
      surfaceAlt: cssVar('--bg-surface-alt', isDark ? '#0f172a' : '#f8fafc'),
    };
  }

  function svgEl(tag, attrs = {}) {
    const el = document.createElementNS(SVG_NS, tag);
    for (const [k, v] of Object.entries(attrs)) {
      if (v !== undefined && v !== null) {
        el.setAttribute(k, String(v));
      }
    }
    return el;
  }

  function getTooltip() {
    if (!tooltipEl) {
      tooltipEl = document.createElement('div');
      tooltipEl.className = 'chart-tooltip';
      tooltipEl.setAttribute('role', 'tooltip');
      tooltipEl.hidden = true;
      document.body.appendChild(tooltipEl);
    }
    return tooltipEl;
  }

  function showTooltip(evt, title, detail) {
    const tip = getTooltip();
    tip.textContent = '';
    const strong = document.createElement('strong');
    strong.textContent = String(title || '');
    tip.appendChild(strong);
    if (detail) {
      const span = document.createElement('span');
      span.textContent = String(detail);
      tip.appendChild(span);
    }
    tip.hidden = false;

    const pad = 12;
    const x = (evt && typeof evt.clientX === 'number') ? evt.clientX : 100;
    const y = (evt && typeof evt.clientY === 'number') ? evt.clientY : 100;
    const rect = tip.getBoundingClientRect();
    let left = x + pad;
    let top = y - rect.height - pad;
    if (left + rect.width > window.innerWidth - 8) {
      left = Math.max(8, x - rect.width - pad);
    }
    if (top < 8) {
      top = y + pad;
    }
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  }

  function hideTooltip() {
    if (tooltipEl) {
      tooltipEl.hidden = true;
    }
  }

  function attachTooltip(target, title, detail) {
    target.style.cursor = 'pointer';
    target.addEventListener('mouseenter', (e) => showTooltip(e, title, detail));
    target.addEventListener('mousemove', (e) => showTooltip(e, title, detail));
    target.addEventListener('mouseleave', hideTooltip);
    target.addEventListener('focus', () => {
      const r = target.getBoundingClientRect();
      showTooltip({ clientX: r.left + r.width / 2, clientY: r.top }, title, detail);
    });
    target.addEventListener('blur', hideTooltip);
  }

  function renderEmpty(container, msg) {
    container.textContent = '';
    const div = document.createElement('div');
    div.className = 'chart-empty';
    div.textContent = msg || 'No data available for the selected range.';
    container.appendChild(div);
  }

  function shortLabel(str, maxLen) {
    const s = String(str ?? '');
    return s.length > maxLen ? s.slice(0, maxLen - 1) + '…' : s;
  }

  function compactNum(n) {
    const abs = Math.abs(n);
    if (abs >= 10000000) return (n / 10000000).toFixed(1) + 'Cr';
    if (abs >= 100000) return (n / 100000).toFixed(1) + 'L';
    if (abs >= 1000) return (n / 1000).toFixed(1) + 'k';
    return Number.isInteger(n) ? String(n) : n.toFixed(1);
  }

  function registerChart(container, fn, config) {
    const idx = registry.findIndex((r) => r.container === container);
    if (idx >= 0) {
      registry[idx] = { container, fn, config };
    } else {
      registry.push({ container, fn, config });
    }
  }

  /**
   * 1. Pure-SVG Line Chart (with subtle gradient fill & interactive points)
   */
  function drawLine(container, cfg, register = true) {
    if (!container) return;
    if (register) registerChart(container, drawLine, cfg);

    const labels = Array.isArray(cfg.labels) ? cfg.labels : [];
    const values = Array.isArray(cfg.values) ? cfg.values.map((v) => Number(v) || 0) : [];
    if (labels.length === 0 || values.length === 0) {
      renderEmpty(container, cfg.emptyText);
      return;
    }

    const fmt = typeof cfg.formatValue === 'function' ? cfg.formatValue : (v) => String(v);
    const t = themeColors();
    const color = cfg.color || t.accent;
    const W = 680;
    const H = cfg.height || 260;
    const padL = 56;
    const padR = 20;
    const padT = 18;
    const padB = 42;
    const plotW = W - padL - padR;
    const plotH = H - padT - padB;

    const maxVal = Math.max(1, ...values);
    const niceMax = maxVal * 1.12;
    const n = values.length;

    const xAt = (i) => n === 1 ? (padL + plotW / 2) : (padL + (i / (n - 1)) * plotW);
    const yAt = (v) => padT + plotH - (Math.max(0, v) / niceMax) * plotH;

    container.textContent = '';
    const svg = svgEl('svg', {
      viewBox: `0 0 ${W} ${H}`,
      class: 'svg-chart',
      role: 'img',
      'aria-label': cfg.ariaLabel || 'Line chart',
    });

    const gradId = 'lg-' + Math.random().toString(36).slice(2, 9);
    const defs = svgEl('defs');
    const lg = svgEl('linearGradient', { id: gradId, x1: '0', y1: '0', x2: '0', y2: '1' });
    lg.appendChild(svgEl('stop', { offset: '0%', 'stop-color': color, 'stop-opacity': '0.28' }));
    lg.appendChild(svgEl('stop', { offset: '100%', 'stop-color': color, 'stop-opacity': '0.02' }));
    defs.appendChild(lg);
    svg.appendChild(defs);

    // Horizontal gridlines + Y-axis labels
    const ticks = 4;
    for (let i = 0; i <= ticks; i++) {
      const val = (niceMax / ticks) * i;
      const y = yAt(val);
      svg.appendChild(svgEl('line', {
        x1: padL, y1: y, x2: W - padR, y2: y,
        stroke: t.border, 'stroke-width': 1, 'stroke-dasharray': i === 0 ? '' : '3 3',
      }));
      const lbl = svgEl('text', {
        x: padL - 8, y: y + 4,
        'text-anchor': 'end', fill: t.muted, 'font-size': 11,
      });
      lbl.textContent = compactNum(val);
      svg.appendChild(lbl);
    }

    // Area & polyline path
    const pts = values.map((v, i) => [xAt(i), yAt(v)]);
    if (cfg.area !== false && pts.length >= 2) {
      const areaD = `M ${pts[0][0]} ${padT + plotH} `
        + pts.map((p) => `L ${p[0]} ${p[1]}`).join(' ')
        + ` L ${pts[pts.length - 1][0]} ${padT + plotH} Z`;
      svg.appendChild(svgEl('path', { d: areaD, fill: `url(#${gradId})` }));
    }

    if (pts.length >= 2) {
      const lineD = pts.map((p, i) => `${i === 0 ? 'M' : 'L'} ${p[0]} ${p[1]}`).join(' ');
      svg.appendChild(svgEl('path', {
        d: lineD, fill: 'none', stroke: color, 'stroke-width': 2.6,
        'stroke-linecap': 'round', 'stroke-linejoin': 'round',
      }));
    }

    // X-axis labels (thin out automatically if many points)
    const step = Math.max(1, Math.ceil(n / 8));
    labels.forEach((lab, i) => {
      if (i % step !== 0 && i !== n - 1) return;
      const lbl = svgEl('text', {
        x: xAt(i), y: H - 14,
        'text-anchor': 'middle', fill: t.muted, 'font-size': 11,
      });
      lbl.textContent = shortLabel(lab, 11);
      svg.appendChild(lbl);
    });

    // Interactive data points
    pts.forEach(([px, py], i) => {
      const hit = svgEl('circle', {
        cx: px, cy: py, r: 9, fill: 'transparent', tabindex: 0,
        'aria-label': `${labels[i]}: ${fmt(values[i])}`,
      });
      const dot = svgEl('circle', {
        cx: px, cy: py, r: n > 24 ? 3 : 4.2,
        fill: t.surface, stroke: color, 'stroke-width': 2.4,
      });
      svg.appendChild(dot);
      svg.appendChild(hit);
      attachTooltip(hit, labels[i], fmt(values[i]));
    });

    container.appendChild(svg);
  }

  /**
   * 2. Pure-SVG Bar Chart (vertical or horizontal)
   */
  function drawBar(container, cfg, register = true) {
    if (!container) return;
    if (register) registerChart(container, drawBar, cfg);

    const labels = Array.isArray(cfg.labels) ? cfg.labels : [];
    const values = Array.isArray(cfg.values) ? cfg.values.map((v) => Number(v) || 0) : [];
    if (labels.length === 0 || values.length === 0) {
      renderEmpty(container, cfg.emptyText);
      return;
    }

    const fmt = typeof cfg.formatValue === 'function' ? cfg.formatValue : (v) => String(v);
    const t = themeColors();
    const colors = Array.isArray(cfg.colors) && cfg.colors.length ? cfg.colors : [cfg.color || t.accent];
    const maxVal = Math.max(1, ...values.map((v) => Math.abs(v)));

    container.textContent = '';

    if (cfg.horizontal) {
      const rowH = 30;
      const W = 620;
      const padL = 155;
      const padR = 72;
      const padT = 10;
      const padB = 12;
      const H = Math.max(120, padT + padB + labels.length * rowH);
      const plotW = W - padL - padR;

      const svg = svgEl('svg', {
        viewBox: `0 0 ${W} ${H}`,
        class: 'svg-chart',
        role: 'img',
        'aria-label': cfg.ariaLabel || 'Horizontal bar chart',
      });

      labels.forEach((lab, i) => {
        const v = values[i];
        const y = padT + i * rowH;
        const barH = 18;
        const barW = Math.max(3, (Math.max(0, v) / maxVal) * plotW);
        const fill = colors[i % colors.length];

        const lbl = svgEl('text', {
          x: padL - 10, y: y + barH - 4,
          'text-anchor': 'end', fill: t.text, 'font-size': 11.5, 'font-weight': 500,
        });
        lbl.textContent = shortLabel(lab, 21);
        svg.appendChild(lbl);

        svg.appendChild(svgEl('rect', {
          x: padL, y: y + 2, width: plotW, height: barH, rx: 4,
          fill: t.surfaceAlt, stroke: t.border, 'stroke-width': 0.8,
        }));

        const bar = svgEl('rect', {
          x: padL, y: y + 2, width: barW, height: barH, rx: 4,
          fill, tabindex: 0, 'aria-label': `${lab}: ${fmt(v)}`,
        });
        const extra = Array.isArray(cfg.subLabels) && cfg.subLabels[i] ? ` (${cfg.subLabels[i]})` : '';
        attachTooltip(bar, lab, fmt(v) + extra);
        svg.appendChild(bar);

        const valTxt = svgEl('text', {
          x: padL + plotW + 8, y: y + barH - 4,
          'text-anchor': 'start', fill: t.muted, 'font-size': 11,
        });
        valTxt.textContent = compactNum(v);
        svg.appendChild(valTxt);
      });

      container.appendChild(svg);
      return;
    }

    // Vertical bar chart
    const W = 620;
    const H = cfg.height || 240;
    const padL = 52;
    const padR = 16;
    const padT = 18;
    const padB = 42;
    const plotW = W - padL - padR;
    const plotH = H - padT - padB;
    const niceMax = maxVal * 1.12;

    const svg = svgEl('svg', {
      viewBox: `0 0 ${W} ${H}`,
      class: 'svg-chart',
      role: 'img',
      'aria-label': cfg.ariaLabel || 'Bar chart',
    });

    for (let i = 0; i <= 4; i++) {
      const val = (niceMax / 4) * i;
      const y = padT + plotH - (val / niceMax) * plotH;
      svg.appendChild(svgEl('line', {
        x1: padL, y1: y, x2: W - padR, y2: y,
        stroke: t.border, 'stroke-width': 1, 'stroke-dasharray': i === 0 ? '' : '3 3',
      }));
      const lbl = svgEl('text', {
        x: padL - 8, y: y + 4, 'text-anchor': 'end', fill: t.muted, 'font-size': 11,
      });
      lbl.textContent = compactNum(val);
      svg.appendChild(lbl);
    }

    const slotW = plotW / labels.length;
    const barW = Math.min(48, Math.max(10, slotW * 0.6));

    labels.forEach((lab, i) => {
      const v = Math.max(0, values[i]);
      const bh = (v / niceMax) * plotH;
      const x = padL + i * slotW + (slotW - barW) / 2;
      const y = padT + plotH - bh;
      const fill = colors[i % colors.length];

      const rect = svgEl('rect', {
        x, y, width: barW, height: Math.max(2, bh), rx: 4,
        fill, tabindex: 0, 'aria-label': `${lab}: ${fmt(v)}`,
      });
      attachTooltip(rect, lab, fmt(v));
      svg.appendChild(rect);

      const xl = svgEl('text', {
        x: x + barW / 2, y: H - 14, 'text-anchor': 'middle', fill: t.muted, 'font-size': 11,
      });
      xl.textContent = shortLabel(lab, 10);
      svg.appendChild(xl);
    });

    container.appendChild(svg);
  }

  /**
   * 3. Pure-SVG Donut Chart + Accessible Legend
   */
  function drawDonut(container, cfg, register = true) {
    if (!container) return;
    if (register) registerChart(container, drawDonut, cfg);

    const labels = Array.isArray(cfg.labels) ? cfg.labels : [];
    const values = Array.isArray(cfg.values) ? cfg.values.map((v) => Math.max(0, Number(v) || 0)) : [];
    const total = values.reduce((a, b) => a + b, 0);
    if (labels.length === 0 || total <= 0) {
      renderEmpty(container, cfg.emptyText);
      return;
    }

    const fmt = typeof cfg.formatValue === 'function' ? cfg.formatValue : (v) => String(v);
    const t = themeColors();
    const colors = Array.isArray(cfg.colors) && cfg.colors.length ? cfg.colors : PALETTE;

    container.textContent = '';
    const wrap = document.createElement('div');
    wrap.className = 'donut-layout';

    const size = 210;
    const cx = size / 2;
    const cy = size / 2;
    const r = 74;
    const strokeW = 28;
    const circ = 2 * Math.PI * r;

    const svg = svgEl('svg', {
      viewBox: `0 0 ${size} ${size}`,
      class: 'svg-donut',
      role: 'img',
      'aria-label': cfg.ariaLabel || 'Donut chart',
    });

    svg.appendChild(svgEl('circle', {
      cx, cy, r, fill: 'none', stroke: t.border, 'stroke-width': strokeW,
    }));

    let offset = 0;
    const legend = document.createElement('ul');
    legend.className = 'chart-legend';

    labels.forEach((lab, i) => {
      const v = values[i];
      if (v <= 0) return;
      const frac = v / total;
      const segLen = frac * circ;
      const color = colors[i % colors.length];
      const pctStr = (frac * 100).toFixed(1) + '%';

      const seg = svgEl('circle', {
        cx, cy, r,
        fill: 'none',
        stroke: color,
        'stroke-width': strokeW,
        'stroke-dasharray': `${segLen} ${circ - segLen}`,
        'stroke-dashoffset': -offset,
        transform: `rotate(-90 ${cx} ${cy})`,
        tabindex: 0,
        'aria-label': `${lab}: ${fmt(v)} (${pctStr})`,
      });
      attachTooltip(seg, lab, `${fmt(v)} (${pctStr})`);
      svg.appendChild(seg);
      offset += segLen;

      const li = document.createElement('li');
      const sw = document.createElement('span');
      sw.className = 'legend-swatch';
      sw.style.background = color;
      const nameSpan = document.createElement('span');
      nameSpan.className = 'legend-label';
      nameSpan.textContent = lab;
      const valSpan = document.createElement('strong');
      valSpan.className = 'legend-val';
      valSpan.textContent = `${fmt(v)} (${pctStr})`;
      li.appendChild(sw);
      li.appendChild(nameSpan);
      li.appendChild(valSpan);
      legend.appendChild(li);
    });

    const centerVal = svgEl('text', {
      x: cx, y: cy + 2, 'text-anchor': 'middle', fill: t.text, 'font-size': 15, 'font-weight': 700,
    });
    centerVal.textContent = cfg.centerLabel || compactNum(total);
    svg.appendChild(centerVal);

    if (cfg.centerSub) {
      const centerSub = svgEl('text', {
        x: cx, y: cy + 18, 'text-anchor': 'middle', fill: t.muted, 'font-size': 10.5,
      });
      centerSub.textContent = cfg.centerSub;
      svg.appendChild(centerSub);
    }

    wrap.appendChild(svg);
    wrap.appendChild(legend);
    container.appendChild(wrap);
  }

  /**
   * 4. Pure-SVG Hour-of-Day x Day-of-Week Heatmap
   */
  function drawHeatmap(container, cfg, register = true) {
    if (!container) return;
    if (register) registerChart(container, drawHeatmap, cfg);

    const rows = Array.isArray(cfg.rows) ? cfg.rows : [];
    const cols = Array.isArray(cfg.cols) ? cfg.cols : [];
    const matrix = Array.isArray(cfg.matrix) ? cfg.matrix : [];
    if (!rows.length || !cols.length) {
      renderEmpty(container, cfg.emptyText);
      return;
    }

    const fmt = typeof cfg.formatValue === 'function' ? cfg.formatValue : (v) => String(v);
    const t = themeColors();
    let maxVal = 0;
    for (let r = 0; r < rows.length; r++) {
      for (let c = 0; c < cols.length; c++) {
        const v = Number((matrix[r] && matrix[r][c]) || 0);
        if (v > maxVal) maxVal = v;
      }
    }

    const padL = 42;
    const padT = 22;
    const cellW = 24;
    const cellH = 22;
    const gap = 3;
    const W = padL + cols.length * (cellW + gap) + 10;
    const H = padT + rows.length * (cellH + gap) + 8;

    container.textContent = '';
    const svg = svgEl('svg', {
      viewBox: `0 0 ${W} ${H}`,
      class: 'svg-chart',
      role: 'img',
      'aria-label': cfg.ariaLabel || 'Sales by hour-of-day heatmap',
    });

    cols.forEach((col, c) => {
      if (c % 2 !== 0 && cols.length > 12) return;
      const lbl = svgEl('text', {
        x: padL + c * (cellW + gap) + cellW / 2,
        y: 14,
        'text-anchor': 'middle',
        fill: t.muted,
        'font-size': 10,
      });
      lbl.textContent = String(col);
      svg.appendChild(lbl);
    });

    rows.forEach((rowLab, r) => {
      const rl = svgEl('text', {
        x: padL - 6,
        y: padT + r * (cellH + gap) + cellH / 2 + 4,
        'text-anchor': 'end',
        fill: t.muted,
        'font-size': 10.5,
      });
      rl.textContent = rowLab;
      svg.appendChild(rl);

      cols.forEach((colLab, c) => {
        const v = Number((matrix[r] && matrix[r][c]) || 0);
        const ratio = maxVal > 0 ? v / maxVal : 0;
        const opacity = v <= 0 ? 1 : (0.18 + ratio * 0.82);
        const fill = v <= 0 ? t.surfaceAlt : t.accent;

        const rect = svgEl('rect', {
          x: padL + c * (cellW + gap),
          y: padT + r * (cellH + gap),
          width: cellW,
          height: cellH,
          rx: 4,
          fill,
          'fill-opacity': opacity.toFixed(2),
          stroke: t.border,
          'stroke-width': 0.8,
          tabindex: 0,
          'aria-label': `${rowLab} ${colLab}:00 — ${fmt(v)}`,
        });
        attachTooltip(rect, `${rowLab} • ${colLab}:00`, fmt(v));
        svg.appendChild(rect);
      });
    });

    container.appendChild(svg);
  }

  function redrawAll() {
    registry.forEach((entry) => {
      if (document.body.contains(entry.container)) {
        entry.fn(entry.container, entry.config, false);
      }
    });
  }

  // Auto-redraw charts whenever dark/light theme changes
  if (typeof MutationObserver !== 'undefined') {
    const obs = new MutationObserver((mutations) => {
      for (const m of mutations) {
        if (m.attributeName === 'data-theme') {
          redrawAll();
          break;
        }
      }
    });
    obs.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  }

  global.PharmaciaCharts = {
    PALETTE,
    line: drawLine,
    bar: drawBar,
    donut: drawDonut,
    heatmap: drawHeatmap,
    redrawAll,
  };
})(window);
