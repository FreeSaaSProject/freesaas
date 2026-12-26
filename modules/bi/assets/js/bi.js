(function () {
  function qs(sel, root) {
    return (root || document).querySelector(sel);
  }

  function isTextEntry(el) {
    if (!el || !el.tagName) return false;
    var tag = el.tagName.toLowerCase();
    if (tag === 'textarea') return true;
    if (tag === 'input') {
      var type = (el.type || 'text').toLowerCase();
      return type === 'text' || type === 'search' || type === 'email' || type === 'number' || type === 'password' || type === 'url' || type === 'tel';
    }
    if (el.isContentEditable) return true;
    return !!(el.closest && el.closest('[contenteditable="true"]'));
  }

  function setSelectValue(sel, value) {
    if (!sel) return;
    var v = String(value);
    var found = false;
    Array.prototype.forEach.call(sel.options, function (opt) {
      if (opt.value === v) found = true;
    });
    if (!found) {
      var opt = document.createElement('option');
      opt.value = v;
      opt.textContent = v;
      sel.appendChild(opt);
    }
    sel.value = v;
  }

  function currentGrain(form) {
    var grainEl = qs('select[name="grain"]', form);
    if (grainEl && grainEl.value === 'year') return 'year';
    return form.getAttribute('data-bi-grain') === 'year' ? 'year' : 'month';
  }

  function syncGrainUi(form) {
    var grain = currentGrain(form);
    form.setAttribute('data-bi-grain', grain);
    var monthWrap = qs('[data-bi-month-wrap]', form);
    if (monthWrap) monthWrap.hidden = grain === 'year';
  }

  function shiftMonth(form, dir) {
    var yearEl = qs('select[name="year"]', form);
    var monthEl = qs('select[name="month"]', form);
    if (!yearEl) return;
    var y = parseInt(yearEl.value, 10) || (new Date()).getFullYear();
    if (currentGrain(form) === 'year') {
      setSelectValue(yearEl, y + dir);
      syncNavAttrs(form);
      return;
    }
    if (!monthEl) return;
    var m = parseInt(monthEl.value, 10) || ((new Date()).getMonth() + 1);
    m += dir;
    if (m < 1) {
      m = 12;
      y -= 1;
    } else if (m > 12) {
      m = 1;
      y += 1;
    }
    setSelectValue(yearEl, y);
    setSelectValue(monthEl, m);
    syncNavAttrs(form);
  }

  function syncNavAttrs(form) {
    var yearEl = qs('select[name="year"]', form);
    var monthEl = qs('select[name="month"]', form);
    if (!yearEl) return;
    syncGrainUi(form);
    var y = parseInt(yearEl.value, 10);
    var m = monthEl ? (parseInt(monthEl.value, 10) || 1) : 1;
    var prevM = m - 1;
    var prevY = y;
    if (prevM < 1) {
      prevM = 12;
      prevY -= 1;
    }
    var nextM = m + 1;
    var nextY = y;
    if (nextM > 12) {
      nextM = 1;
      nextY += 1;
    }
    if (currentGrain(form) === 'year') {
      prevY = y - 1;
      nextY = y + 1;
      prevM = m;
      nextM = m;
    }
    form.setAttribute('data-prev-year', String(prevY));
    form.setAttribute('data-prev-month', String(prevM));
    form.setAttribute('data-next-year', String(nextY));
    form.setAttribute('data-next-month', String(nextM));
  }

  function appendLog(msg) {
    var log = qs('#bi-progress-log');
    var footer = qs('#bi-build-footer');
    if (footer) footer.hidden = false;
    if (!log) return;
    var line = document.createElement('div');
    line.className = 'bi-log-line';
    line.textContent = msg;
    log.appendChild(line);
    log.scrollTop = log.scrollHeight;
    var status = qs('#bi-progress-status');
    if (status) status.textContent = msg;
  }

  window.biProgressFromFrame = function (msg) {
    appendLog(msg);
  };

  var biChartInstances = [];
  var biEchartsPromise = null;
  var biReduceMotion = false;
  try {
    biReduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  } catch (e) { /* ignore */ }

  var biPalettes = {
    default: ['#4285f4', '#fb923c', '#22c55e', '#a855f7', '#ec4899', '#14b8a6', '#eab308', '#ef4444', '#6366f1', '#0ea5e9'],
    ocean: ['#0ea5e9', '#6366f1', '#14b8a6', '#3b82f6', '#a855f7', '#06b6d4', '#2563eb', '#2dd4bf'],
    sunset: ['#f97316', '#e11d48', '#eab308', '#a855f7', '#fb7185', '#f59e0b', '#dc2626', '#c026d3'],
    forest: ['#16a34a', '#0d9488', '#65a30d', '#2563eb', '#84cc16', '#059669', '#ca8a04', '#7c3aed']
  };

  /** Charts inside root (everything when omitted) and charts whose element has left the page. */
  function destroyBiCharts(root) {
    root = root || document;
    biChartInstances = biChartInstances.filter(function (c) {
      var el = c.getDom && c.getDom();
      if (el && document.contains(el) && !root.contains(el)) return true;
      try { c.dispose(); } catch (e) { /* ignore */ }
      return false;
    });
    root.querySelectorAll('[data-bi-spark-done]').forEach(function (el) {
      el.removeAttribute('data-bi-spark-done');
    });
  }

  function echartsUrl() {
    var cfg = window.biWorkConfig || {};
    if (cfg.echartsUrl) return cfg.echartsUrl;
    return '/modules/bi/assets/vendor/echarts/echarts.min.js';
  }

  function loadEcharts() {
    if (typeof echarts !== 'undefined') {
      return Promise.resolve();
    }
    if (biEchartsPromise) {
      return biEchartsPromise;
    }
    biEchartsPromise = new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = echartsUrl();
      s.async = true;
      s.onload = function () { resolve(); };
      s.onerror = function () { reject(new Error('echarts_load_failed')); };
      document.head.appendChild(s);
    });
    return biEchartsPromise;
  }

  function cssVar(name, fallback) {
    var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
    return v || fallback;
  }

  function themeColors() {
    return {
      text: cssVar('--text', '#0f172a'),
      muted: cssVar('--muted', '#64748b'),
      line: cssVar('--line', 'rgba(15,23,42,0.08)'),
      panel: cssVar('--bg-panel', '#ffffff')
    };
  }

  function paletteOf(name) {
    return biPalettes[name] || biPalettes.default;
  }

  function resolveColor(c, i, pal) {
    if (!c) return pal[i % pal.length];
    if (c.charAt(0) === '#') return c;
    var named = { blue: 0, orange: 1, green: 2, purple: 3, pink: 4, teal: 5 };
    if (named[c] != null) return pal[named[c] % pal.length];
    return pal[i % pal.length];
  }

  function pctTick(v) {
    if (v == null || !isFinite(v)) return '';
    var n = Math.round(v * 10) / 10;
    return (Math.abs(n - Math.round(n)) < 0.05 ? String(Math.round(n)) : String(n)) + '%';
  }

  function axisNumber(v) {
    return Number(v).toLocaleString(document.documentElement.lang || undefined);
  }

  function formatChartValue(v, fmt) {
    if (v == null || v === '') return '';
    if (typeof v === 'object' && v !== null && v.value != null) v = v.value;
    if (v == null || !isFinite(Number(v))) return '';
    var n = Number(v);
    if (fmt === 'pct' || fmt === 'percent') return pctTick(n);
    if (fmt === 'int') return String(Math.round(n));
    if (fmt === 'money') {
      var r = Math.round(n);
      var s = String(Math.abs(r));
      var parts = [];
      while (s.length > 3) {
        parts.unshift(s.slice(-3));
        s = s.slice(0, -3);
      }
      if (s) parts.unshift(s);
      return (r < 0 ? '−' : '') + parts.join('\u00a0');
    }
    if (fmt === 'dec1') {
      var d1 = Math.round(n * 10) / 10;
      return (Math.abs(d1 - Math.round(d1)) < 0.05 ? String(Math.round(d1)) : d1.toFixed(1));
    }
    if (Math.abs(n - Math.round(n)) < 0.005) return String(Math.round(n));
    return String(Math.round(n * 10) / 10);
  }

  function valueLabelFormatter(fmt) {
    return function (params) {
      var raw = params && params.value != null ? params.value : params;
      return formatChartValue(raw, fmt);
    };
  }

  function legendBottom(theme) {
    return {
      type: 'scroll',
      orient: 'horizontal',
      bottom: 0,
      left: 'center',
      textStyle: { color: theme.text },
      pageIconColor: theme.muted,
      pageTextStyle: { color: theme.muted }
    };
  }

  function buildEchartsOption(payload, theme) {
    var type = payload.chart_type || 'line';
    var opts = payload.options || {};
    var pal = paletteOf(opts.palette || 'default');
    var labels = payload.labels || [];
    var seriesIn = payload.datasets || [];
    var percentAxis = payload.percent_axis || {};
    var anim = biReduceMotion ? false : { duration: 700, easing: 'cubicOut' };
    var pointColors = Array.isArray(payload.point_colors) ? payload.point_colors : null;
    var hasPointColors = !!(pointColors && pointColors.length);
    var colorBy = (opts.color_by === 'field' || opts.color_by === 'category' || opts.color_by === 'series')
      ? opts.color_by
      : (hasPointColors
        ? 'field'
        : ((seriesIn.length === 1 && (type === 'bar' || type === 'doughnut' || type === 'pie') && !opts.stacked)
          ? 'category'
          : 'series'));

    function colorAt(i) {
      // Match UsersRepository::badgeHtml default when staff color is empty.
      if (hasPointColors && i < pointColors.length) {
        var pc = pointColors[i];
        if (pc && typeof pc === 'string' && pc.charAt(0) === '#') return pc;
        return '#64748b';
      }
      return pal[i % pal.length];
    }

    if (type === 'gauge' && payload.gauge) {
      var g = payload.gauge;
      return {
        animation: !biReduceMotion,
        series: [{
          type: 'gauge',
          min: g.min != null ? g.min : 0,
          max: g.max != null ? g.max : 100,
          progress: { show: true, width: 14 },
          axisLine: { lineStyle: { width: 14 } },
          axisTick: { show: false },
          splitLine: { length: 8, lineStyle: { width: 2, color: theme.line } },
          axisLabel: { color: theme.muted, distance: 16 },
          pointer: { length: '60%', width: 5 },
          detail: { valueAnimation: !biReduceMotion, formatter: '{value}', color: theme.text, fontSize: 22 },
          data: [{ value: g.value, name: labels[0] || '' }],
          title: { color: theme.muted }
        }]
      };
    }

    if (type === 'heatmap' && payload.special) {
      var sp = payload.special;
      var cells = (sp.cells || []).map(function (c) {
        return [c.xi, c.yi, c.value];
      });
      return {
        animation: !biReduceMotion,
        tooltip: { position: 'top' },
        grid: { left: 48, right: 24, top: 24, bottom: 48 },
        xAxis: { type: 'category', data: sp.x_categories || labels, splitArea: { show: true }, axisLabel: { color: theme.muted } },
        yAxis: { type: 'category', data: sp.y_categories || [], splitArea: { show: true }, axisLabel: { color: theme.muted } },
        visualMap: {
          min: 0,
          max: Math.max.apply(null, cells.map(function (c) { return c[2] || 0; }).concat([1])),
          calculable: true,
          orient: 'horizontal',
          left: 'center',
          bottom: 0,
          inRange: { color: ['#e0f2fe', '#0284c7'] },
          textStyle: { color: theme.muted }
        },
        series: [{ type: 'heatmap', data: cells, label: { show: !!opts.show_values }, emphasis: { itemStyle: { shadowBlur: 8 } } }]
      };
    }

    if (type === 'treemap' && payload.special) {
      var items = payload.special.items || [];
      var treeData;
      if (items.length && items[0].group != null) {
        var groups = {};
        items.forEach(function (it) {
          var gname = it.group || '—';
          if (!groups[gname]) groups[gname] = { name: gname, children: [] };
          groups[gname].children.push({ name: it.name, value: it.value });
        });
        treeData = Object.keys(groups).map(function (k) { return groups[k]; });
      } else {
        treeData = items;
      }
      return {
        animation: !biReduceMotion,
        series: [{
          type: 'treemap',
          data: treeData,
          label: { show: true, formatter: '{b}' },
          upperLabel: { show: true, height: 22 },
          itemStyle: { borderColor: theme.panel, borderWidth: 2, gapWidth: 2 },
          levels: [{ itemStyle: { borderWidth: 0, gapWidth: 4 } }, { colorSaturation: [0.35, 0.55] }]
        }]
      };
    }

    if (type === 'sankey' && payload.special) {
      return {
        animation: !biReduceMotion,
        tooltip: { trigger: 'item' },
        series: [{
          type: 'sankey',
          data: payload.special.nodes || [],
          links: payload.special.links || [],
          emphasis: { focus: 'adjacency' },
          lineStyle: { color: 'gradient', curveness: 0.5 },
          label: { color: theme.text }
        }]
      };
    }

    var hasRight = false;
    var colorByCategory = colorBy === 'category' || colorBy === 'field';
    var series = seriesIn.map(function (ser, i) {
      var st = ser.chart_type || type;
      var color = resolveColor(ser.color, i, pal);
      var yIndex = ser.y_axis === 'right' ? 1 : 0;
      if (yIndex === 1) hasRight = true;
      var fmt = ser.format || (ser.as_percent ? 'pct' : '');
      var base = {
        name: ser.label || ('s' + i),
        data: ser.data || [],
        yAxisIndex: yIndex,
        color: color,
        asPercent: !!ser.as_percent,
        pct: Array.isArray(ser.pct) ? ser.pct : null,
        format: fmt
      };
      var labelOpts = opts.show_values
        ? {
          show: true,
          position: (st === 'bar' && opts.horizontal) ? 'right' : 'top',
          color: theme.muted,
          fontSize: 10,
          formatter: valueLabelFormatter(fmt)
        }
        : undefined;
      if (st === 'doughnut' || st === 'pie') {
        return Object.assign(base, {
          type: 'pie',
          radius: st === 'doughnut' ? ['38%', '62%'] : '62%',
          center: seriesIn.length > 1 ? [((i % 2) * 50 + 25) + '%', '44%'] : ['50%', '44%'],
          itemStyle: { borderRadius: 4, borderColor: theme.panel, borderWidth: 2 },
          label: {
            color: theme.text,
            formatter: function (p) {
              return p.name + '\n' + formatChartValue(p.value, fmt);
            }
          },
          data: labels.map(function (lab, li) {
            return {
              name: lab,
              value: (ser.data || [])[li] || 0,
              itemStyle: { color: colorAt(li) }
            };
          }),
          yAxisIndex: undefined
        });
      }
      if (st === 'funnel') {
        return Object.assign(base, {
          type: 'funnel',
          left: '12%',
          width: '76%',
          label: { color: theme.text, formatter: valueLabelFormatter(fmt) },
          data: labels.map(function (lab, li) {
            return {
              name: lab,
              value: (ser.data || [])[li] || 0,
              itemStyle: { color: colorAt(li) }
            };
          }),
          yAxisIndex: undefined
        });
      }
      if (st === 'radar') {
        return Object.assign(base, {
          type: 'radar',
          data: [{ name: base.name, value: ser.data || [] }],
          areaStyle: { opacity: 0.15 },
          yAxisIndex: undefined
        });
      }
      if (st === 'area' || (st === 'line' && opts.stacked)) {
        return Object.assign(base, {
          type: 'line',
          smooth: !!opts.smooth,
          areaStyle: { opacity: 0.22 },
          stack: opts.stacked ? 'total' : undefined,
          showSymbol: labels.length <= 40,
          label: labelOpts
        });
      }
      if (st === 'bar') {
        var barData = ser.data || [];
        if ((colorByCategory || hasPointColors) && !opts.stacked) {
          barData = barData.map(function (v, li) {
            return { value: v, itemStyle: { color: colorAt(li) } };
          });
        }
        return Object.assign(base, {
          type: 'bar',
          stack: opts.stacked ? 'total' : undefined,
          barMaxWidth: 36,
          data: barData,
          label: labelOpts
        });
      }
      return Object.assign(base, {
        type: 'line',
        smooth: !!opts.smooth,
        showSymbol: labels.length <= 40,
        label: labelOpts
      });
    });

    var isPolar = series.every(function (s) { return s.type === 'pie' || s.type === 'funnel'; });
    var isRadar = series.every(function (s) { return s.type === 'radar'; });
    var hideSeriesLegend = colorByCategory && seriesIn.length === 1 && !isPolar;

    if (isRadar) {
      return {
        animation: !biReduceMotion,
        animationDuration: anim.duration,
        color: pal,
        legend: legendBottom(theme),
        tooltip: {},
        radar: {
          indicator: labels.map(function (lab) { return { name: lab }; }),
          axisName: { color: theme.muted }
        },
        series: series
      };
    }

    if (isPolar) {
      return {
        animation: !biReduceMotion,
        animationDuration: anim.duration,
        color: pal,
        legend: legendBottom(theme),
        tooltip: {
          trigger: 'item',
          formatter: function (p) {
            var ser = seriesIn[p.seriesIndex] || {};
            var fmt = ser.format || '';
            return (p.marker || '') + ' ' + esc(p.name) + ': ' + formatChartValue(p.value, fmt);
          }
        },
        series: series
      };
    }

    var moneyAxis = seriesIn.some(function (s) { return s.format === 'money' && s.y_axis !== 'right'; });
    var moneyAxisRight = seriesIn.some(function (s) { return s.format === 'money' && s.y_axis === 'right'; });
    var yAxis = [{
      type: 'value',
      position: 'left',
      axisLabel: {
        color: theme.muted,
        formatter: percentAxis.left
          ? pctTick
          : (moneyAxis ? function (v) { return formatChartValue(v, 'money'); } : axisNumber)
      },
      splitLine: { lineStyle: { color: theme.line } },
      max: percentAxis.left ? 100 : undefined
    }];
    if (hasRight) {
      yAxis.push({
        type: 'value',
        position: 'right',
        axisLabel: {
          color: theme.muted,
          formatter: percentAxis.right
            ? pctTick
            : (moneyAxisRight ? function (v) { return formatChartValue(v, 'money'); } : axisNumber)
        },
        splitLine: { show: false },
        max: percentAxis.right ? 100 : undefined
      });
    }

    var markLine = null;
    if (opts.target && opts.target.value != null) {
      markLine = {
        symbol: 'none',
        data: [{
          yAxis: opts.target.value,
          label: { formatter: opts.target.label || String(opts.target.value), color: theme.muted },
          lineStyle: { type: 'dashed', color: '#f59e0b' }
        }]
      };
      series.forEach(function (s) {
        if (s.type === 'line' || s.type === 'bar') s.markLine = markLine;
      });
    }

    var categoryAxis = {
      type: 'category',
      data: labels,
      axisLabel: {
        color: theme.muted,
        hideOverlap: true,
        interval: 0,
        rotate: (!opts.horizontal && labels.length > 6) ? 30 : 0
      },
      axisLine: { lineStyle: { color: theme.line } }
    };
    var option = {
      animation: !biReduceMotion,
      animationDuration: anim.duration,
      color: pal,
      legend: hideSeriesLegend
        ? { show: false }
        : { textStyle: { color: theme.text }, top: 0 },
      tooltip: {
        trigger: 'axis',
        axisPointer: { type: opts.stacked ? 'shadow' : 'cross' },
        formatter: function (params) {
          if (!params || !params.length) return '';
          var head = params[0].axisValueLabel || params[0].name || '';
          var lines = [esc(head)];
          params.forEach(function (p) {
            var ser = seriesIn[p.seriesIndex] || {};
            var text = p.marker + ' ' + esc(p.seriesName) + ': ';
            if (ser.as_percent) text += pctTick(p.value);
            else {
              text += formatChartValue(p.value, ser.format || '');
              if (ser.pct && ser.pct[p.dataIndex] != null) text += ' (' + pctTick(ser.pct[p.dataIndex]) + ')';
            }
            lines.push(text);
          });
          return lines.join('<br/>');
        }
      },
      grid: {
        left: 48,
        right: hasRight ? 48 : 24,
        top: hideSeriesLegend ? 16 : 40,
        bottom: (!opts.horizontal && labels.length > 6) ? 56 : 36,
        containLabel: true
      },
      series: series
    };
    if (opts.horizontal) {
      option.xAxis = yAxis;
      option.yAxis = categoryAxis;
      // First row on top; the value scale stays at the bottom.
      categoryAxis.inverse = !!opts.top_down;
      if (opts.top_down) yAxis[0].position = 'bottom';
      series.forEach(function (s) {
        if (s.yAxisIndex != null) {
          s.xAxisIndex = s.yAxisIndex;
          delete s.yAxisIndex;
        }
      });
    } else {
      option.xAxis = categoryAxis;
      option.yAxis = yAxis;
    }
    return option;
  }

  function bindChartClicks(chart, payload) {
    var links = payload.point_links;
    if (!links) return;
    chart.off('click');
    chart.on('click', function (params) {
      var idx = params.dataIndex;
      if (idx == null) return;
      var link = links[idx] || links[String(idx)];
      if (link && link.href) {
        window.open(link.href, '_blank', 'noopener');
      }
    });
  }

  function renderSparks(root) {
    if (!root || typeof echarts === 'undefined') return;
    var nodes = root.querySelectorAll('[data-bi-spark]');
    Array.prototype.forEach.call(nodes, function (el) {
      if (el.getAttribute('data-bi-spark-done')) return;
      var raw = el.getAttribute('data-bi-spark') || '[]';
      var data;
      try { data = JSON.parse(raw); } catch (e) { return; }
      if (!data || !data.length) return;
      el.setAttribute('data-bi-spark-done', '1');
      var chart = echarts.init(el, null, { renderer: 'canvas', width: 72, height: 28 });
      chart.setOption({
        animation: !biReduceMotion,
        grid: { left: 0, right: 0, top: 2, bottom: 2 },
        xAxis: { type: 'category', show: false, data: data.map(function (_, i) { return i; }) },
        yAxis: { type: 'value', show: false },
        series: [{ type: 'line', data: data, showSymbol: false, lineStyle: { width: 1.5, color: '#38bdf8' }, areaStyle: { opacity: 0.15, color: '#38bdf8' } }]
      });
      biChartInstances.push(chart);
    });
  }

  /** Names come from data and from the assistant; ECharts puts a tooltip string into the page as HTML. */
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  function renderBiCharts(root) {
    if (!root) return;
    destroyBiCharts(root);
    var nodes = root.querySelectorAll('.bi-chart-wrap');
    if (!nodes.length) {
      // still may have sparks only — load echarts if sparks exist
      if (root.querySelector('[data-bi-spark]')) {
        loadEcharts().then(function () { renderSparks(root); }).catch(function () {});
      }
      return;
    }
    loadEcharts().then(function () {
      if (typeof echarts === 'undefined') return;
      var theme = themeColors();
      Array.prototype.forEach.call(nodes, function (wrap) {
        var host = wrap.querySelector('.bi-chart-host');
        var dataEl = wrap.querySelector('.bi-chart-data');
        if (!host || !dataEl) return;
        var payload;
        try {
          payload = JSON.parse(dataEl.textContent || '{}');
        } catch (e) {
          return;
        }
        if (echarts.getInstanceByDom(host)) return;
        var chart = echarts.init(host, null, { renderer: 'canvas' });
        if (window.ResizeObserver) {
          new ResizeObserver(function () {
            if (!chart.isDisposed()) chart.resize();
          }).observe(host);
        }
        chart.setOption(buildEchartsOption(payload, theme), true);
        bindChartClicks(chart, payload);
        biChartInstances.push(chart);
      });
      renderSparks(root);
      if (!window.__biChartResizeBound) {
        window.__biChartResizeBound = true;
        window.addEventListener('resize', function () {
          biChartInstances.forEach(function (c) {
            try { c.resize(); } catch (e) { /* ignore */ }
          });
        });
      }
    }).catch(function () {
      var msg = (window.biWorkConfig && window.biWorkConfig.i18n && window.biWorkConfig.i18n.chartUnavailable)
        || 'Chart library unavailable';
      Array.prototype.forEach.call(nodes, function (wrap) {
        if (!wrap.querySelector('.bi-chart-fallback')) {
          var p = document.createElement('p');
          p.className = 'muted bi-chart-fallback';
          p.textContent = msg;
          wrap.appendChild(p);
        }
      });
    });
  }

  function revealSections(root) {
    if (!root || biReduceMotion) return;
    var secs = root.querySelectorAll('[data-bi-reveal]');
    Array.prototype.forEach.call(secs, function (el, i) {
      el.style.animationDelay = (i * 60) + 'ms';
      el.classList.add('is-visible');
    });
  }

  function animateCounters(root) {
    if (!root || biReduceMotion) return;
    var deltas = root.querySelectorAll('[data-bi-delta]');
    Array.prototype.forEach.call(deltas, function (el) {
      el.classList.add('bi-delta-pop');
    });
  }

  window.biWorkDone = function (data) {
    var strip = qs('#bi-progress-strip');
    var report = qs('#bi-report');
    if (strip) {
      strip.classList.remove('is-running');
      strip.hidden = true;
    }
    destroyBiCharts();
    if (report) {
      if (data && data.ok && data.html) {
        report.innerHTML = data.html;
        revealSections(report);
        animateCounters(report);
        renderBiCharts(report);
      } else {
        report.innerHTML = '<p class="flash-err">' + (data && data.error ? data.error : 'error') + '</p>';
      }
    }
  };

  // Public entry for other modules that render `.bi-chart-wrap` markup (e.g. timetrack day chart).
  window.biRenderCharts = renderBiCharts;
  document.addEventListener('freesaas:content', function (e) { renderBiCharts(e.target); });

  function buildWorkUrl(cfg, form, action) {
    var fd = new FormData(form);
    var params = new URLSearchParams();
    params.set('action', action || cfg.action || 'run');
    if (!action || action === 'run') params.set('stream', '1');
    if (cfg.family) params.set('family', cfg.family);
    if (cfg.shareToken) params.set('share', cfg.shareToken);
    fd.forEach(function (v, k) {
      if (k === 'family' && cfg.family) return;
      if (k === 'share' && cfg.shareToken) return;
      if (v === '' || v === null) return;
      if ((k === 'id_operator' || k === 'id_admin' || k === 'id_good') && String(v) === '0') return;
      params.set(k, String(v));
    });
    var base = cfg.workUrl || '/bi/work';
    return base + (base.indexOf('?') >= 0 ? '&' : '?') + params.toString();
  }

  var runTimer = null;

  function startRun(cfg, form, immediate) {
    var doStart = function () {
      var strip = qs('#bi-progress-strip');
      var log = qs('#bi-progress-log');
      var footer = qs('#bi-build-footer');
      var frame = qs('#bi-work-frame');
      var report = qs('#bi-report');
      if (!frame) return;
      if (log) log.innerHTML = '';
      if (footer) footer.hidden = false;
      if (report) report.innerHTML = '';
      if (strip) {
        strip.hidden = false;
        strip.classList.add('is-running');
      }
      var status = qs('#bi-progress-status');
      if (status) status.textContent = status.getAttribute('data-running') || 'Running…';
      frame.src = buildWorkUrl(cfg, form);
    };
    if (runTimer) clearTimeout(runTimer);
    if (immediate) {
      doStart();
    } else {
      runTimer = setTimeout(doStart, 180);
    }
  }

  function setPresentMode(on) {
    document.documentElement.classList.toggle('bi-present', !!on);
    var btn = qs('[data-bi-present]');
    if (btn) {
      btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    }
    setTimeout(function () {
      biChartInstances.forEach(function (c) {
        try { c.resize(); } catch (e) { /* ignore */ }
      });
    }, 50);
  }

  function bindPresent() {
    document.querySelectorAll('[data-bi-present]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        setPresentMode(!document.documentElement.classList.contains('bi-present'));
      });
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && document.documentElement.classList.contains('bi-present')) {
        setPresentMode(false);
      }
    });
  }

  function bindRun() {
    var cfg = window.biWorkConfig;
    if (!cfg) return;
    var form = qs('#bi-run-form');
    if (!form) return;

    var stripStatus = qs('#bi-progress-status');
    if (stripStatus) {
      stripStatus.setAttribute('data-running', stripStatus.textContent || 'Running…');
    }

    syncNavAttrs(form);

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      startRun(cfg, form, true);
    });

    form.querySelectorAll('[data-bi-auto]').forEach(function (el) {
      el.addEventListener('change', function () {
        syncNavAttrs(form);
        startRun(cfg, form, false);
      });
    });

    form.querySelectorAll('[data-bi-xlsx]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        syncNavAttrs(form);
        window.location.href = buildWorkUrl(cfg, form, 'xlsx');
      });
    });

    form.querySelectorAll('[data-bi-nav-dir]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var dir = parseInt(btn.getAttribute('data-bi-nav-dir') || '0', 10);
        if (!dir) return;
        shiftMonth(form, dir);
        startRun(cfg, form, true);
      });
    });

    document.addEventListener('keydown', function (e) {
      if (e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey) return;
      if (document.documentElement.classList.contains('bi-present')) return;
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      if (isTextEntry(e.target)) return;
      e.preventDefault();
      shiftMonth(form, e.key === 'ArrowLeft' ? -1 : 1);
      startRun(cfg, form, true);
    }, true);

    if (cfg.autoRun) {
      startRun(cfg, form, true);
    }
  }

  function bindSharesAudience() {
    var audience = qs('#bi-share-audience');
    var staffBox = qs('#bi-share-staff-box');
    var ttl = qs('#bi-share-ttl');
    if (!audience) return;
    var sync = function () {
      var isStaff = audience.value === 'staff';
      if (staffBox) staffBox.hidden = !isStaff;
      if (ttl) {
        Array.prototype.forEach.call(ttl.options, function (opt) {
          if (opt.getAttribute('data-bi-ttl-staff-only') === '1') {
            opt.hidden = !isStaff;
            opt.disabled = !isStaff;
          }
        });
        var cur = ttl.options[ttl.selectedIndex];
        if (cur && cur.disabled) {
          ttl.value = '1d';
        }
      }
    };
    audience.addEventListener('change', sync);
    sync();
  }

  function bindCopy() {
    document.querySelectorAll('[data-bi-copy]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var sel = btn.getAttribute('data-bi-copy');
        var el = sel ? qs(sel) : null;
        var text = el ? (el.textContent || '') : '';
        if (!text) return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text);
        }
      });
    });
  }

  function bindThemeRerender() {
    if (window.__biThemeObs) return;
    window.__biThemeObs = true;
    var last = document.documentElement.getAttribute('data-theme') || '';
    var obs = new MutationObserver(function () {
      var next = document.documentElement.getAttribute('data-theme') || '';
      if (next === last) return;
      last = next;
      if (!document.querySelector('.bi-chart-wrap, [data-bi-spark]')) return;
      renderBiCharts(document);
    });
    obs.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
  }

  function bindImportToggle() {
    var btn = qs('#bi-import-toggle');
    var panel = qs('#bi-import-panel');
    if (!btn || !panel) return;
    btn.addEventListener('click', function () {
      var open = panel.hasAttribute('hidden');
      if (open) {
        panel.removeAttribute('hidden');
        btn.setAttribute('aria-expanded', 'true');
      } else {
        panel.setAttribute('hidden', '');
        btn.setAttribute('aria-expanded', 'false');
      }
    });
  }

  function bind() {
    bindRun();
    bindSharesAudience();
    bindCopy();
    bindPresent();
    bindThemeRerender();
    bindImportToggle();
    // Server-rendered panels (webanalytics dashboard, embeds) never go through biWorkDone.
    revealSections(document);
    animateCounters(document);
    if (document.querySelector('.bi-chart-wrap, [data-bi-spark]')) {
      renderBiCharts(document);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bind);
  } else {
    bind();
  }
})();
