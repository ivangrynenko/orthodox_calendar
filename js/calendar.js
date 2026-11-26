/**
 * @file
 * Orthodox Calendar behaviors.
 */

(function (Drupal, once, drupalSettings) {
  'use strict';

  const WEEK_TITLE_FEAST_IDS = new Set([
    'sunday_of_the_forefathers',
    'sunday_before_nativity',
    'sunday_after_nativity',
    'zacchaeus_sunday',
    'publican_pharisee_sunday',
    'prodigal_son_sunday',
    'meatfare_sunday',
    'cheesefare_sunday',
    'first_sunday_lent',
    'second_sunday_lent',
    'third_sunday_lent',
    'fourth_sunday_lent',
    'fifth_sunday_lent',
    'thomas_sunday',
    'myrrhbearers_sunday',
    'paralytic_sunday',
    'samaritan_woman_sunday',
    'blind_man_sunday',
    'fathers_first_council_sunday',
    'all_saints_sunday',
    'all_saints_russia_sunday',
  ]);

  const HOLY_WEEK_DAILY_FEAST_IDS = new Set([
    'great_monday',
    'great_tuesday',
    'great_wednesday',
    'great_thursday',
    'great_friday',
    'great_saturday',
  ]);

  const NON_HOLIDAY_BORDER_FEAST_IDS = new Set([
    // Lazarus Saturday should not have a red month-grid border.
    'lazarus_saturday',
    // Holy Week daily titles are rendered without month-grid holiday border.
    'great_monday',
    'great_tuesday',
    'great_wednesday',
    'great_thursday',
    'great_friday',
    'great_saturday',
    // Legacy payload fallback: movable feast IDs that may still arrive
    // as `kind: feast` and should remain non-holiday in month-grid.
    'synaxis_kiev_caves_saints',
    'life_giving_spring',
    'forefeast_ascension',
    'leave_taking_ascension',
    'holy_spirit_monday',
    'leave_taking_pentecost',
  ]);

  const NON_HOLIDAY_FEAST_IDS = new Set([
    // Legacy payload fallback for events that may still arrive as feast.
    'synaxis_all_venerable_fathers',
  ]);

  const FEAST_SAINT_TYPE_IDS = new Set([1, 2]);
  const HOLY_WEEK_EVENT_ID = 'holy_week';
  const CHEESEFARE_WEEK_EVENT_ID = 'cheesefare_week';

  /**
   * API Client for Orthodox Calendar.
   */
  class OrthodoxCalendarAPI {
    constructor() {
      this.cache = new Map();
      this.cacheTtl = 60 * 60 * 1000;
    }

    /**
     * Returns the proxy base URL, refusing any non-proxy configuration.
     *
     * This prevents accidental direct calls to the external API from the
     * browser which would fail due to CORS/CSP in most environments.
     */
    getProxyBaseUrl() {
      const defaultProxyPath = '/api/orthodox-calendar/proxy/month';
      const configured = drupalSettings?.orthodoxCalendar?.proxy_url;

      if (typeof configured !== 'string' || configured.trim() === '') {
        return defaultProxyPath;
      }

      const url = new URL(configured, window.location.origin);
      if (url.origin !== window.location.origin) {
        return defaultProxyPath;
      }

      if (!url.pathname.startsWith(defaultProxyPath)) {
        return defaultProxyPath;
      }

      return url.pathname;
    }

    /**
     * Returns the API home URL.
     */
    getApiHomeUrl() {
      const defaultApiUrl = 'https://api.ispovednik.org';
      const configured = drupalSettings?.orthodoxCalendar?.api_home_url;

      if (typeof configured !== 'string' || configured.trim() === '') {
        return defaultApiUrl;
      }

      try {
        return new URL(configured, window.location.origin).toString();
      }
      catch (error) {
        return defaultApiUrl;
      }
    }

    /**
     * Fetch month data with caching.
     */
    async getMonth(year, month) {
      const cacheKey = `month-${year}-${month}`;
      const cached = this.cache.get(cacheKey);
      if (cached && cached.expiresAt > Date.now()) {
        return cached.data;
      }

      // Use local proxy to avoid CORS.
      const baseUrl = this.getProxyBaseUrl();
      const requestUrl = new URL(`${baseUrl}/${year}/${month}`, window.location.origin);
      requestUrl.searchParams.set('lang', 'ru');
      const response = await fetch(requestUrl.toString(), {
        cache: 'no-store',
      });
      if (!response.ok) {
        throw new Error(`API Error: ${response.status}`);
      }

      const result = await response.json();
      this.cache.set(cacheKey, {
        data: result.data,
        expiresAt: Date.now() + this.cacheTtl,
      });
      return result.data;
    }
  }

  class OrthodoxCalendarWidget {
    constructor(container, api) {
      this.container = container;
      this.api = api;
      this.state = null;
    }

    init() {
      const now = new Date();
      const activeDate = this.getActiveDateFromPath();

      this.state = {
        currentDate: activeDate
          ? new Date(activeDate.getFullYear(), activeDate.getMonth(), 1)
          : new Date(now.getFullYear(), now.getMonth(), 1),
        activeDate: activeDate,
      };

      this.fetchAndRender();
    }

    getActiveDateFromPath() {
      const pathParts = window.location.pathname.split('/');
      // Path format: /orthodox-calendar/YYYY/MM/DD
      if (pathParts.length >= 5 && pathParts[pathParts.length - 4] === 'orthodox-calendar') {
        const y = parseInt(pathParts[pathParts.length - 3], 10);
        const m = parseInt(pathParts[pathParts.length - 2], 10);
        const d = parseInt(pathParts[pathParts.length - 1], 10);
        if (!isNaN(y) && !isNaN(m) && !isNaN(d)) {
          return new Date(y, m - 1, d);
        }
      }
      return null;
    }

    async fetchAndRender() {
      const year = this.state.currentDate.getFullYear();
      const month = this.state.currentDate.getMonth() + 1;
      const prevMonthRef = month === 1
        ? {year: year - 1, month: 12}
        : {year, month: month - 1};
      const nextMonthRef = month === 12
        ? {year: year + 1, month: 1}
        : {year, month: month + 1};

      let monthData;
      try {
        // Current month is required. Adjacent months are optional enrichment
        // for better tooltips on overflow cells and should never block render.
        monthData = await this.api.getMonth(year, month);
      } catch (error) {
        console.warn('Orthodox Calendar:', error);
        this.renderError();
        return;
      }

      const [prevResult, nextResult] = await Promise.allSettled([
        this.api.getMonth(prevMonthRef.year, prevMonthRef.month),
        this.api.getMonth(nextMonthRef.year, nextMonthRef.month),
      ]);
      const prevMonthData = prevResult.status === 'fulfilled' ? prevResult.value : {};
      const nextMonthData = nextResult.status === 'fulfilled' ? nextResult.value : {};
      this.render(monthData, prevMonthData, nextMonthData);
      this.prefetchAdjacentMonths(year, month);
    }

    renderError() {
      const message = document.createElement('div');
      message.className = 'messages messages--error';
      message.textContent = Drupal.t('Ошибка загрузки данных календаря.');
      this.container.replaceChildren(message);
    }

    render(monthData, prevMonthData = {}, nextMonthData = {}) {
      const year = this.state.currentDate.getFullYear();
      const month = this.state.currentDate.getMonth();
      const today = new Date();
      const prevMonthDate = new Date(year, month - 1, 1);
      const nextMonthDate = new Date(year, month + 1, 1);
      const prevMonthLabel = this.getMonthYearLabel(prevMonthDate);
      const nextMonthLabel = this.getMonthYearLabel(nextMonthDate);
      const prevMonthTooltip = Drupal.t('Предыдущий месяц: @month', {'@month': prevMonthLabel});
      const nextMonthTooltip = Drupal.t('Следующий месяц: @month', {'@month': nextMonthLabel});
      const isOnTodayPath = Boolean(this.state.activeDate && this.isSameDay(this.state.activeDate, today));
      const isCurrentMonthToday = this.state.currentDate.getFullYear() === today.getFullYear()
        && this.state.currentDate.getMonth() === today.getMonth();
      const isTodayButtonDisabled = isOnTodayPath && isCurrentMonthToday;

      const calendar = document.createElement('div');
      calendar.className = 'orthodox-calendar';
      calendar.setAttribute('role', 'group');
      calendar.setAttribute('aria-label', Drupal.t('Православный календарь'));

      const header = document.createElement('div');
      header.className = 'orthodox-calendar__header';
      const headerMain = document.createElement('div');
      headerMain.className = 'orthodox-calendar__header-main';

      const prevButton = this.createMonthButton('prev', prevMonthTooltip);
      const title = document.createElement('span');
      title.className = 'orthodox-calendar__title';
      title.textContent = `${this.getMonthName(month)} ${year}`;
      const nextButton = this.createMonthButton('next', nextMonthTooltip);

      headerMain.append(prevButton, title, nextButton);
      header.appendChild(headerMain);
      calendar.appendChild(header);

      const grid = document.createElement('div');
      grid.className = 'orthodox-calendar__grid';
      grid.setAttribute('role', 'grid');
      grid.setAttribute('aria-label', Drupal.t('Календарная сетка'));
      this.appendDayNames(grid);
      grid.appendChild(this.getGridFragment(year, month, monthData, prevMonthData, nextMonthData, today));
      calendar.appendChild(grid);

      const meta = document.createElement('div');
      meta.className = 'orthodox-calendar__meta';
      meta.appendChild(this.createLegend());

      const metaActions = document.createElement('div');
      metaActions.className = 'orthodox-calendar__meta-actions';
      const headerActions = document.createElement('div');
      headerActions.className = 'orthodox-calendar__header-actions orthodox-calendar__header-actions--below-grid';
      headerActions.appendChild(this.createTodayButton(isTodayButtonDisabled));
      metaActions.append(headerActions, this.createWebmasterLink());
      meta.appendChild(metaActions);
      calendar.appendChild(meta);

      const tooltip = document.createElement('div');
      tooltip.className = 'orthodox-calendar__tooltip js-orthodox-calendar-tooltip';
      tooltip.setAttribute('role', 'tooltip');
      tooltip.setAttribute('aria-hidden', 'true');

      this.container.replaceChildren(calendar, tooltip);

      this.attachEvents();
    }

    createMonthButton(direction, label) {
      const button = document.createElement('button');
      button.className = `orthodox-calendar__btn js-${direction}-month`;
      button.setAttribute('aria-label', label);
      button.dataset.dateLabel = label;
      button.appendChild(this.createMonthButtonIcon(direction));

      return button;
    }

    createMonthButtonIcon(direction) {
      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('width', '10');
      svg.setAttribute('height', '10');
      svg.setAttribute('viewBox', '0 0 16 16');
      svg.setAttribute('fill', 'none');
      svg.setAttribute('aria-hidden', 'true');

      const polyline = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
      polyline.setAttribute('points', direction === 'prev' ? '10 2 4 8 10 14' : '6 2 12 8 6 14');
      polyline.setAttribute('stroke', 'currentColor');
      polyline.setAttribute('stroke-width', '2');
      polyline.setAttribute('stroke-linecap', 'round');
      polyline.setAttribute('stroke-linejoin', 'round');
      svg.appendChild(polyline);

      return svg;
    }

    appendDayNames(grid) {
      [
        [Drupal.t('Пн'), false],
        [Drupal.t('Вт'), false],
        [Drupal.t('Ср'), false],
        [Drupal.t('Чт'), false],
        [Drupal.t('Пт'), false],
        [Drupal.t('Сб'), true],
        [Drupal.t('Вс'), true],
      ].forEach(([label, isWeekend]) => {
        const dayName = document.createElement('div');
        dayName.className = `orthodox-calendar__day-name${isWeekend ? ' orthodox-calendar__day-name--weekend' : ''}`;
        dayName.textContent = label;
        grid.appendChild(dayName);
      });
    }

    getGridFragment(year, month, monthData, prevMonthData, nextMonthData, today) {
      const firstDay = new Date(year, month, 1).getDay();
      const daysInMonth = new Date(year, month + 1, 0).getDate();
      const offset = firstDay === 0 ? 6 : firstDay - 1;
      const totalCells = 42;
      const prevMonthDays = new Date(year, month, 0).getDate();

      const fragment = document.createDocumentFragment();
      for (let index = 0; index < totalCells; index++) {
        const dayNumber = index - offset + 1;
        const isCurrentMonth = dayNumber >= 1 && dayNumber <= daysInMonth;
        const date = new Date(year, month, dayNumber);
        const weekday = date.getDay();
        const isSunday = weekday === 0;

        if (!isCurrentMonth) {
          const adjacentDay = dayNumber < 1 ? prevMonthDays + dayNumber : dayNumber - daysInMonth;
          const adjacentDate = dayNumber < 1
            ? new Date(year, month - 1, adjacentDay)
            : new Date(year, month + 1, adjacentDay);
          const adjacentDataSource = dayNumber < 1 ? prevMonthData : nextMonthData;
          const adjacentClasses = ['orthodox-calendar__day', 'orthodox-calendar__day--adjacent', 'js-orthodox-calendar-day'];
          if (isSunday) {
            adjacentClasses.push('orthodox-calendar__day--sunday');
          }
          const adjacentDateStr = this.formatIsoDate(adjacentDate);
          const adjacentDayData = adjacentDataSource?.[adjacentDateStr];
          const adjacentUrl = `/orthodox-calendar/${adjacentDate.getFullYear()}/${String(adjacentDate.getMonth() + 1).padStart(2, '0')}/${String(adjacentDate.getDate()).padStart(2, '0')}`;
          const adjacentTooltipData = this.getTooltipData(adjacentDayData, adjacentDate);
          const adjacentAriaLabel = this.buildAriaLabel(adjacentTooltipData);

          fragment.appendChild(this.createDayLink({
            href: adjacentUrl,
            className: adjacentClasses.join(' '),
            ariaLabel: adjacentAriaLabel,
            date: adjacentDateStr,
            tooltipData: adjacentTooltipData,
            label: adjacentDay,
          }));
          continue;
        }

        const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(dayNumber).padStart(2, '0')}`;
        const dayData = monthData[dateStr];
        const isToday = this.isSameDay(date, today);
        const isActive = this.state.activeDate && this.isSameDay(date, this.state.activeDate);

        const classes = ['orthodox-calendar__day', 'js-orthodox-calendar-day'];
        if (isSunday) {
          classes.push('orthodox-calendar__day--sunday');
        }
        if (isToday) classes.push('orthodox-calendar__day--today');

        const fasting = dayData?.fasting;
        const isCheesefareWeek = this.isCheesefareWeek(dayData);
        const isSolidWeek = fasting?.isSolidWeek === true || isCheesefareWeek;
        const isFastingDay = (fasting?.isFasting || fasting?.is_fasting) && !isCheesefareWeek;

        if (isSolidWeek) {
          classes.push('orthodox-calendar__day--solid-week');
        }
        else if (isFastingDay) {
          classes.push('orthodox-calendar__day--fasting');
        }

        const saints = Array.isArray(dayData?.saints) ? dayData.saints : [];
        const events = Array.isArray(dayData?.events) ? dayData.events : [];

        const hasFeastSaint = saints.some((saint) => {
          const typeId = Number(saint?.typeId ?? saint?.type_id);
          return FEAST_SAINT_TYPE_IDS.has(typeId);
        });

        const isHolyWeekDay = events.some((event) => {
          if (event?.kind !== 'week') {
            return false;
          }
          const eventId = this.normalizeEventId(event?.id);
          return eventId === HOLY_WEEK_EVENT_ID;
        });

        const hasRegularEvent = events.some((event) => {
          const eventKind = event?.kind;
          const eventId = this.normalizeEventId(event?.id);

          if (eventKind === 'event') {
            return true;
          }

          if (eventKind === 'feast') {
            return this.isNonHolidayFeastId(eventId);
          }

          if (eventKind === 'week' || eventKind === 'memorial') {
            return false;
          }

          // Safe fallback: unknown kinds are treated as regular non-holiday
          // items so we do not over-promote the active cell styling.
          return true;
        });

        if (isActive && !isToday && !isHolyWeekDay && !hasRegularEvent) {
          classes.push('orthodox-calendar__day--active');
        }

        const hasFeastEvent = events.some((event) => {
          const eventKind = event?.kind;

          if (eventKind === 'event') {
            return false;
          }

          if (eventKind !== 'feast') {
            return false;
          }

          const eventId = this.normalizeEventId(event?.id);
          if (!this.isHolidayFeastId(eventId)) {
            return false;
          }

          if (this.isNonHolidayBorderFeastId(eventId)) {
            return false;
          }

          return true;
        });
        const hasMemorialEvent = events.some((event) => {
          if (event?.kind !== 'memorial') {
            return false;
          }

          const eventId = typeof event?.id === 'string' ? event.id.toLowerCase() : '';
          const label = typeof event?.label === 'string' ? event.label.toLowerCase() : '';

          return (
            eventId === 'radonitsa' ||
            eventId.includes('saturday') ||
            label.includes('поминовение усопших') ||
            label.includes('родительская')
          );
        });

        const isHoliday = Boolean(
          dayData?.isHoliday ||
          dayData?.is_holiday ||
          hasFeastSaint ||
          hasFeastEvent ||
          dayData?.movable?.type === 'great_feast' ||
          dayData?.movable_feast?.rank === 'great'
        );

        const isMemorial = Boolean(
          !isHolyWeekDay && (
            dayData?.isMemorial ||
            dayData?.is_memorial ||
            hasMemorialEvent ||
            dayData?.memorial
          )
        );

        if (isMemorial) {
          classes.push('orthodox-calendar__day--memorial');
        }

        if (isHoliday) {
          classes.push('orthodox-calendar__day--holiday');
        }

        const dayUrl = `/orthodox-calendar/${year}/${String(month + 1).padStart(2, '0')}/${String(dayNumber).padStart(2, '0')}`;
        const tooltipData = this.getTooltipData(dayData, date);
        const ariaLabel = this.buildAriaLabel(tooltipData);

        fragment.appendChild(this.createDayLink({
          href: dayUrl,
          className: classes.join(' '),
          ariaLabel,
          date: dateStr,
          tooltipData,
          label: dayNumber,
        }));
      }

      return fragment;
    }

    createDayLink(options) {
      const link = document.createElement('a');
      link.href = options.href;
      link.className = options.className;
      link.setAttribute('aria-label', options.ariaLabel);
      link.dataset.date = options.date;
      link.dataset.dateLabel = options.tooltipData.dateLabel;
      link.dataset.julianLabel = options.tooltipData.julianLabel;
      link.dataset.holidayLabel = options.tooltipData.holidayLabel;
      link.dataset.weekLabel = options.tooltipData.weekLabel;
      link.dataset.titleItems = JSON.stringify(options.tooltipData.titleItems);
      link.dataset.fastingLabel = options.tooltipData.fastingLabel;
      link.dataset.weddingLabel = options.tooltipData.weddingLabel;
      link.textContent = String(options.label);

      return link;
    }

    attachEvents() {
      this.tooltip = this.container.querySelector('.js-orthodox-calendar-tooltip');

      const prev = this.container.querySelector('.js-prev-month');
      if (prev) {
        // Defensive: prevent browser-native tooltips in case stale/cached markup
        // still injects a title attribute.
        prev.removeAttribute('title');
        prev.addEventListener('mouseenter', () => this.showTooltip(prev));
        prev.addEventListener('mouseleave', () => this.hideTooltip());
        prev.addEventListener('focus', () => this.showTooltip(prev));
        prev.addEventListener('blur', () => this.hideTooltip());
        prev.addEventListener('keydown', (event) => {
          if (event.key === 'Escape') {
            this.hideTooltip();
            prev.blur();
          }
        });
        prev.addEventListener('click', () => {
          this.state.currentDate.setMonth(this.state.currentDate.getMonth() - 1);
          this.fetchAndRender();
        });
      }

      const next = this.container.querySelector('.js-next-month');
      if (next) {
        // Defensive: prevent browser-native tooltips in case stale/cached markup
        // still injects a title attribute.
        next.removeAttribute('title');
        next.addEventListener('mouseenter', () => this.showTooltip(next));
        next.addEventListener('mouseleave', () => this.hideTooltip());
        next.addEventListener('focus', () => this.showTooltip(next));
        next.addEventListener('blur', () => this.hideTooltip());
        next.addEventListener('keydown', (event) => {
          if (event.key === 'Escape') {
            this.hideTooltip();
            next.blur();
          }
        });
        next.addEventListener('click', () => {
          this.state.currentDate.setMonth(this.state.currentDate.getMonth() + 1);
          this.fetchAndRender();
        });
      }

      const todayButton = this.container.querySelector('.js-orthodox-calendar-today');
      if (todayButton) {
        todayButton.addEventListener('click', () => {
          if (todayButton.disabled || todayButton.getAttribute('aria-disabled') === 'true') {
            return;
          }

          const targetUrl = this.getTodayUrl();
          const currentPath = window.location.pathname.replace(/\/+$/, '');
          const targetPath = targetUrl.replace(/\/+$/, '');

          if (currentPath === targetPath) {
            window.location.reload();
            return;
          }

          window.location.assign(targetUrl);
        });
      }

      const dayCells = this.container.querySelectorAll('.js-orthodox-calendar-day');
      dayCells.forEach((dayCell) => {
        dayCell.addEventListener('mouseenter', () => this.showTooltip(dayCell));
        dayCell.addEventListener('mouseleave', () => this.hideTooltip());
        dayCell.addEventListener('focus', () => this.showTooltip(dayCell));
        dayCell.addEventListener('blur', () => this.hideTooltip());
        dayCell.addEventListener('keydown', (event) => {
          if (event.key === 'Escape') {
            this.hideTooltip();
            dayCell.blur();
          }
          if (['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) {
            const target = this.getKeyboardTarget(dayCell, event.key);
            if (target) {
              event.preventDefault();
              target.focus();
            }
          }
        });
      });
    }

    getMonthName(idx) {
      return [
        Drupal.t('Январь'), Drupal.t('Февраль'), Drupal.t('Март'), Drupal.t('Апрель'),
        Drupal.t('Май'), Drupal.t('Июнь'), Drupal.t('Июль'), Drupal.t('Август'),
        Drupal.t('Сентябрь'), Drupal.t('Октябрь'), Drupal.t('Ноябрь'), Drupal.t('Декабрь')
      ][idx];
    }

    getMonthNameGenitive(idx) {
      return [
        Drupal.t('января'),
        Drupal.t('февраля'),
        Drupal.t('марта'),
        Drupal.t('апреля'),
        Drupal.t('мая'),
        Drupal.t('июня'),
        Drupal.t('июля'),
        Drupal.t('августа'),
        Drupal.t('сентября'),
        Drupal.t('октября'),
        Drupal.t('ноября'),
        Drupal.t('декабря'),
      ][idx];
    }

    getMonthYearLabel(date) {
      return `${this.getMonthName(date.getMonth())} ${date.getFullYear()}`;
    }

    isSameDay(d1, d2) {
      return d1.getFullYear() === d2.getFullYear() && d1.getMonth() === d2.getMonth() && d1.getDate() === d2.getDate();
    }

    prefetchAdjacentMonths(year, month) {
      const prev = month === 1 ? { year: year - 1, month: 12 } : { year, month: month - 1 };
      const next = month === 12 ? { year: year + 1, month: 1 } : { year, month: month + 1 };
      this.api.getMonth(prev.year, prev.month).catch(() => {});
      this.api.getMonth(next.year, next.month).catch(() => {});
    }

    createTodayButton(disabled) {
      const todayLabel = Drupal.t('Сегодня');
      const ariaLabel = Drupal.t('Перейти к сегодняшнему дню');
      const tooltipTitle = Drupal.t('На сегодня');
      const button = document.createElement('button');
      button.type = 'button';
      button.className = `orthodox-calendar__today-btn js-orthodox-calendar-today${disabled ? ' orthodox-calendar__today-btn--disabled' : ''}`;
      button.setAttribute('aria-label', ariaLabel);
      button.title = tooltipTitle;
      button.dataset.tooltip = tooltipTitle;
      button.setAttribute('aria-disabled', disabled ? 'true' : 'false');
      button.disabled = disabled;

      const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
      svg.setAttribute('class', 'orthodox-calendar__today-icon');
      svg.setAttribute('viewBox', '0 0 24 24');
      svg.setAttribute('aria-hidden', 'true');
      svg.setAttribute('focusable', 'false');
      const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
      path.setAttribute('d', 'M8 2a1 1 0 0 1 1 1v1h6V3a1 1 0 1 1 2 0v1h1.5A2.5 2.5 0 0 1 21 6.5v13A2.5 2.5 0 0 1 18.5 22h-13A2.5 2.5 0 0 1 3 19.5v-13A2.5 2.5 0 0 1 5.5 4H7V3a1 1 0 0 1 1-1Zm10.5 8h-13v9.5a.5.5 0 0 0 .5.5h12a.5.5 0 0 0 .5-.5V10ZM7 6H5.5a.5.5 0 0 0-.5.5V8h14V6.5a.5.5 0 0 0-.5-.5H17v1a1 1 0 1 1-2 0V6H9v1a1 1 0 1 1-2 0V6Z');
      svg.appendChild(path);

      const label = document.createElement('span');
      label.className = 'orthodox-calendar__today-label';
      label.textContent = todayLabel;
      button.append(svg, label);

      return button;
    }

    getTodayUrl() {
      const calendarRoot = '/orthodox-calendar';
      const rawPath = window.location.pathname || '';
      const normalizedPath = rawPath.endsWith('/') ? rawPath.slice(0, -1) : rawPath;
      const markerIndex = normalizedPath.lastIndexOf(calendarRoot);
      const prefix = markerIndex > -1 ? normalizedPath.slice(0, markerIndex) : '';

      const now = new Date();
      const year = String(now.getFullYear());
      const month = String(now.getMonth() + 1).padStart(2, '0');
      const day = String(now.getDate()).padStart(2, '0');
      return `${prefix}${calendarRoot}/${year}/${month}/${day}`;
    }

    createLegend() {
      const legend = document.createElement('ul');
      legend.className = 'orthodox-calendar__legend';
      legend.setAttribute('aria-label', Drupal.t('Условные обозначения'));

      [
        ['today', Drupal.t('— сегодня')],
        ['fasting', Drupal.t('— посты')],
        ['holiday', Drupal.t('— праздники')],
        ['memorial', Drupal.t('— поминовение усопших')],
      ].forEach(([type, label]) => {
        const item = document.createElement('li');
        item.className = 'orthodox-calendar__legend-item';
        const swatch = document.createElement('span');
        swatch.className = `orthodox-calendar__legend-swatch orthodox-calendar__legend-swatch--${type}`;
        swatch.setAttribute('aria-hidden', 'true');
        const text = document.createElement('span');
        text.className = 'orthodox-calendar__legend-label';
        text.textContent = label;
        item.append(swatch, text);
        legend.appendChild(item);
      });

      return legend;
    }

    createWebmasterLink() {
      const wrapper = document.createElement('div');
      wrapper.className = 'orthodox-calendar__webmaster-link';

      const link = document.createElement('a');
      link.className = 'orthodox-calendar__webmaster-link-anchor';
      link.href = this.api.getApiHomeUrl();
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.textContent = Drupal.t('Вебмастеру');
      wrapper.appendChild(link);

      return wrapper;
    }

    getTooltipData(dayData, date) {
      const dateLabel = `${date.getDate()} ${this.getMonthNameGenitive(date.getMonth())} ${date.getFullYear()} ${Drupal.t('г.')}`;
      const julianLabel = this.formatJulianDate(dayData?.julianDate || dayData?.julian_date);
      const titleItems = this.getTooltipTitleItems(dayData);
      const weekLabel = titleItems
        .filter((item) => item.type === 'week')
        .map((item) => item.label)
        .join('. ');
      const holidayLabel = titleItems
        .filter((item) => item.type === 'holiday')
        .map((item) => item.label)
        .join('. ');
      const fastingLabel = dayData?.fasting?.description || '';
      const noWedding = Boolean(dayData?.noWedding ?? dayData?.no_wedding);
      const weddingLabel = noWedding ? Drupal.t('Браковенчание не совершается') : '';

      return {
        dateLabel,
        julianLabel,
        weekLabel,
        holidayLabel,
        titleItems,
        fastingLabel,
        weddingLabel,
      };
    }

    buildAriaLabel(tooltipData) {
      const parts = [tooltipData.dateLabel];
      if (tooltipData.julianLabel) {
        parts.push(tooltipData.julianLabel);
      }
      if (Array.isArray(tooltipData.titleItems) && tooltipData.titleItems.length > 0) {
        tooltipData.titleItems.forEach((item) => {
          if (item?.label) {
            parts.push(item.label);
          }
        });
      } else {
        if (tooltipData.holidayLabel) {
          parts.push(tooltipData.holidayLabel);
        }
        if (tooltipData.weekLabel) {
          parts.push(tooltipData.weekLabel);
        }
      }
      if (tooltipData.fastingLabel) {
        parts.push(tooltipData.fastingLabel);
      }
      if (tooltipData.weddingLabel) {
        parts.push(tooltipData.weddingLabel);
      }
      return parts.join('. ');
    }

    normalizeEventId(id) {
      return typeof id === 'string' ? id.toLowerCase() : '';
    }

    isCheesefareWeek(dayData) {
      if (!Array.isArray(dayData?.events)) {
        return false;
      }

      return dayData.events.some((event) => {
        if (event?.kind !== 'week') {
          return false;
        }

        return this.normalizeEventId(event?.id) === CHEESEFARE_WEEK_EVENT_ID;
      });
    }

    isWeekTitleFeastId(id) {
      return id !== '' && WEEK_TITLE_FEAST_IDS.has(id);
    }

    isHolyWeekDailyFeastId(id) {
      return id !== '' && HOLY_WEEK_DAILY_FEAST_IDS.has(id);
    }

    isHolidayFeastId(id) {
      return id !== '' && !this.isWeekTitleFeastId(id) && !this.isNonHolidayFeastId(id);
    }

    isNonHolidayFeastId(id) {
      return id !== '' && NON_HOLIDAY_FEAST_IDS.has(id);
    }

    isNonHolidayBorderFeastId(id) {
      return id !== '' && NON_HOLIDAY_BORDER_FEAST_IDS.has(id);
    }

    isBorderFeastLabel(label) {
      if (typeof label !== 'string') {
        return false;
      }
      const normalized = label.trim();
      if (normalized === '') {
        return false;
      }
      return /^(предпраздн|попраздн|отдание|forefeast|afterfeast|leave[- ]taking)/iu.test(normalized);
    }

    extractBorderFeastLabel(label) {
      const parsed = this.parseBorderFeastLabel(label);
      return parsed ? parsed.title : '';
    }

    parseBorderFeastLabel(label) {
      if (!this.isBorderFeastLabel(label)) {
        return null;
      }
      const normalized = label.trim();
      const [title, remainder = ''] = normalized.split(/\.\s+/, 2);
      const parsedTitle = title ? title.trim() : '';
      if (parsedTitle === '') {
        return null;
      }
      return {
        title: parsedTitle,
        remainder: remainder.trim(),
      };
    }

    getTooltipTitleItems(dayData) {
      if (!dayData) {
        return [];
      }

      const preHolidayWeekItems = [];
      const holidayItems = [];
      const postHolidayWeekItems = [];
      const seenLabels = new Set();

      const pushUnique = (bucket, type, label) => {
        if (typeof label !== 'string') {
          return;
        }
        const normalizedLabel = label.trim();
        if (normalizedLabel === '') {
          return;
        }
        const dedupeKey = normalizedLabel.toLowerCase();
        if (seenLabels.has(dedupeKey)) {
          return;
        }
        seenLabels.add(dedupeKey);
        bucket.push({ type, label: normalizedLabel });
      };

      if (Array.isArray(dayData.events)) {
        dayData.events.forEach((event) => {
          const eventKind = event?.kind;
          const eventLabel = event?.label;

          if (eventKind === 'feast') {
            const eventId = this.normalizeEventId(event?.id);
            if (this.isHolyWeekDailyFeastId(eventId)) {
              pushUnique(preHolidayWeekItems, 'week', eventLabel);
              return;
            }
            const borderFeastEventLabel = this.extractBorderFeastLabel(eventLabel);
            if (borderFeastEventLabel) {
              pushUnique(preHolidayWeekItems, 'week', borderFeastEventLabel);
              return;
            }
            if (this.isWeekTitleFeastId(eventId)) {
              pushUnique(postHolidayWeekItems, 'week', eventLabel);
              return;
            }
            if (this.isNonHolidayFeastId(eventId)) {
              pushUnique(postHolidayWeekItems, 'week', eventLabel);
              return;
            }
            pushUnique(holidayItems, 'holiday', eventLabel);
            return;
          }

          if (eventKind === 'event') {
            const eventId = this.normalizeEventId(event?.id);
            if (this.isHolyWeekDailyFeastId(eventId)) {
              pushUnique(preHolidayWeekItems, 'week', eventLabel);
              return;
            }
            const borderFeastEventLabel = this.extractBorderFeastLabel(eventLabel);
            if (borderFeastEventLabel) {
              pushUnique(preHolidayWeekItems, 'week', borderFeastEventLabel);
              return;
            }
            if (this.isWeekTitleFeastId(eventId) || this.isNonHolidayFeastId(eventId)) {
              pushUnique(postHolidayWeekItems, 'week', eventLabel);
              return;
            }
            pushUnique(postHolidayWeekItems, 'week', eventLabel);
            return;
          }

          if (eventKind === 'memorial') {
            pushUnique(holidayItems, 'holiday', this.formatMemorialLabel(eventLabel));
            return;
          }

          if (eventKind === 'week') {
            pushUnique(postHolidayWeekItems, 'week', eventLabel);
            return;
          }

          // Safe fallback for unknown API kinds.
          pushUnique(postHolidayWeekItems, 'week', eventLabel);
        });
      }

      if (dayData?.movable?.type === 'great_feast' && dayData?.movable?.label) {
        pushUnique(holidayItems, 'holiday', dayData.movable.label);
      }

      if (dayData?.movable_feast?.rank === 'great' && dayData?.movable_feast?.label) {
        pushUnique(holidayItems, 'holiday', dayData.movable_feast.label);
      }

      if (Array.isArray(dayData.saints)) {
        dayData.saints.forEach((saint) => {
          const saintLabel = saint?.name || saint?.title;
          const parsedBorderFeastLabel = this.parseBorderFeastLabel(saintLabel);
          let normalizedSaintLabel = saintLabel;

          if (parsedBorderFeastLabel) {
            pushUnique(preHolidayWeekItems, 'week', parsedBorderFeastLabel.title);
            normalizedSaintLabel = parsedBorderFeastLabel.remainder;
          }

          const typeId = Number(saint?.typeId ?? saint?.type_id);
          if (!FEAST_SAINT_TYPE_IDS.has(typeId)) {
            return;
          }
          pushUnique(holidayItems, 'holiday', normalizedSaintLabel);
        });
      }

      return [...preHolidayWeekItems, ...holidayItems, ...postHolidayWeekItems];
    }

    formatMemorialLabel(label) {
      if (typeof label !== 'string' || label.trim() === '') {
        return '';
      }
      if (label.includes('Поминовение усопших')) {
        return label;
      }
      return `${label}. ${Drupal.t('Поминовение усопших')}`;
    }

    getWeekLabel(dayData) {
      return this.getTooltipTitleItems(dayData)
        .filter((item) => item.type === 'week')
        .map((item) => item.label)
        .join('. ');
    }

    getHolidayLabel(dayData) {
      return this.getTooltipTitleItems(dayData)
        .filter((item) => item.type === 'holiday')
        .map((item) => item.label)
        .join('. ');
    }

    parseTitleItems(value) {
      if (typeof value !== 'string' || value.trim() === '') {
        return [];
      }
      try {
        const parsed = JSON.parse(value);
        if (!Array.isArray(parsed)) {
          return [];
        }
        return parsed.filter((item) => {
          if (!item || typeof item !== 'object') {
            return false;
          }
          if (item.type !== 'week' && item.type !== 'holiday') {
            return false;
          }
          if (typeof item.label !== 'string' || item.label.trim() === '') {
            return false;
          }
          return true;
        });
      } catch (error) {
        return [];
      }
    }

    formatJulianDate(value) {
      if (!value) {
        return '';
      }
      const parsed = this.parseIsoDate(value);
      if (!parsed) {
        return '';
      }
      return `${parsed.getDate()} ${this.getMonthNameGenitive(parsed.getMonth())} ${Drupal.t('ст. ст.')}`;
    }

    parseIsoDate(value) {
      if (typeof value !== 'string') {
        return null;
      }
      const [year, month, day] = value.split('-').map(Number);
      if (!year || !month || !day) {
        return null;
      }
      return new Date(year, month - 1, day);
    }

    formatIsoDate(date) {
      const year = date.getFullYear();
      const month = String(date.getMonth() + 1).padStart(2, '0');
      const day = String(date.getDate()).padStart(2, '0');
      return `${year}-${month}-${day}`;
    }

    getKeyboardTarget(dayCell, key) {
      const dateStr = dayCell.dataset.date;
      const date = this.parseIsoDate(dateStr);
      if (!date) {
        return null;
      }

      const nextDate = new Date(date);
      switch (key) {
        case 'ArrowLeft':
          nextDate.setDate(date.getDate() - 1);
          break;
        case 'ArrowRight':
          nextDate.setDate(date.getDate() + 1);
          break;
        case 'ArrowUp':
          nextDate.setDate(date.getDate() - 7);
          break;
        case 'ArrowDown':
          nextDate.setDate(date.getDate() + 7);
          break;
        default:
          return null;
      }

      const nextDateStr = this.formatIsoDate(nextDate);
      return this.container.querySelector(`.js-orthodox-calendar-day[data-date="${nextDateStr}"]`);
    }

    showTooltip(dayCell) {
      if (!this.tooltip) {
        return;
      }

      const dateLabel = dayCell.dataset.dateLabel || '';
      const julianLabel = dayCell.dataset.julianLabel || '';
      const weekLabel = dayCell.dataset.weekLabel || '';
      const holidayLabel = dayCell.dataset.holidayLabel || '';
      const titleItems = this.parseTitleItems(dayCell.dataset.titleItems || '');
      const fastingLabel = dayCell.dataset.fastingLabel || '';
      const weddingLabel = dayCell.dataset.weddingLabel || '';

      if (!dateLabel) {
        this.hideTooltip();
        return;
      }

      const tooltipDate = document.createElement('div');
      tooltipDate.className = 'orthodox-calendar__tooltip-date';
      tooltipDate.appendChild(document.createTextNode(dateLabel));
      if (julianLabel) {
        const julian = document.createElement('span');
        julian.className = 'orthodox-calendar__tooltip-julian';
        julian.textContent = `(${julianLabel})`;
        tooltipDate.appendChild(document.createTextNode(' '));
        tooltipDate.appendChild(julian);
      }

      const titleElements = [];
      const appendTitleElement = (type, label) => {
        if (!label) {
          return;
        }
        const element = document.createElement('div');
        element.className = type === 'holiday'
          ? 'orthodox-calendar__tooltip-holiday'
          : 'orthodox-calendar__tooltip-week';
        element.textContent = label;
        titleElements.push(element);
      };

      if (titleItems.length > 0) {
        titleItems.forEach((item) => appendTitleElement(item.type, item.label));
      }
      else {
        appendTitleElement('holiday', holidayLabel);
        appendTitleElement('week', weekLabel);
      }

      const tooltipChildren = [tooltipDate, ...titleElements];
      if (fastingLabel) {
        const fasting = document.createElement('div');
        fasting.className = 'orthodox-calendar__tooltip-fasting';
        fasting.textContent = fastingLabel;
        tooltipChildren.push(fasting);
      }
      if (weddingLabel) {
        const wedding = document.createElement('div');
        wedding.className = 'orthodox-calendar__tooltip-warning';
        wedding.textContent = weddingLabel;
        tooltipChildren.push(wedding);
      }
      const arrow = document.createElement('span');
      arrow.className = 'orthodox-calendar__tooltip-arrow';
      arrow.setAttribute('aria-hidden', 'true');
      tooltipChildren.push(arrow);
      this.tooltip.replaceChildren(...tooltipChildren);

      this.tooltip.classList.add('is-visible');
      this.tooltip.setAttribute('aria-hidden', 'false');

      const rect = dayCell.getBoundingClientRect();
      const tooltipRect = this.tooltip.getBoundingClientRect();
      const padding = 8;
      let left = rect.left + rect.width / 2 - tooltipRect.width / 2;
      left = Math.max(padding, Math.min(left, window.innerWidth - tooltipRect.width - padding));
      let top = rect.top - tooltipRect.height - 12;
      if (top < padding) {
        top = rect.bottom + 12;
        this.tooltip.classList.add('is-below');
      } else {
        this.tooltip.classList.remove('is-below');
      }

      this.tooltip.style.left = `${left}px`;
      this.tooltip.style.top = `${top}px`;
    }

    hideTooltip() {
      if (!this.tooltip) {
        return;
      }
      this.tooltip.classList.remove('is-visible', 'is-below');
      this.tooltip.setAttribute('aria-hidden', 'true');
    }
  }

  let sharedApi = null;

  Drupal.behaviors.orthodoxCalendar = {
    attach: function (context) {
      const elements = once('orthodox-calendar', '.js-orthodox-calendar-block', context);
      if (!elements.length) {
        return;
      }

      if (!sharedApi) {
        sharedApi = new OrthodoxCalendarAPI();
      }

      elements.forEach((container) => {
        const widget = new OrthodoxCalendarWidget(container, sharedApi);
        widget.init();
      });
    },
  };

})(Drupal, once, drupalSettings);
