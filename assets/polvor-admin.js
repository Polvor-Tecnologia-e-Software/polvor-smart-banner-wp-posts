(function ($) {
  'use strict';

  var config = window.PolvorWpPosts || {};
  var i18n = config.i18n || {};
  var positions = config.positions || {};

  function t(key, fallback) {
    return i18n[key] || fallback || key;
  }

  /** Minimal sprintf supporting %d, %s and %1$d style placeholders. */
  function format(str) {
    var args = Array.prototype.slice.call(arguments, 1);
    var auto = 0;
    return String(str).replace(/%(?:(\d+)\$)?[ds]/g, function (match, pos) {
      var value = pos ? args[parseInt(pos, 10) - 1] : args[auto++];
      return value === undefined ? match : String(value);
    });
  }

  function debounce(fn, wait) {
    var timer;
    return function () {
      var ctx = this;
      var args = arguments;
      clearTimeout(timer);
      timer = setTimeout(function () { fn.apply(ctx, args); }, wait);
    };
  }

  function formatDate(value) {
    if (!value) {
      return '';
    }
    var parts = value.split('-');
    return parts.length === 3 ? parts[2] + '/' + parts[1] + '/' + parts[0] : value;
  }

  $(function () {
    var $form = $('.polvor-form');
    var $list = $('.polvor-banner-list');
    if (!$list.length) {
      return;
    }

    var template = document.getElementById('polvor-banner-template');
    var $saveStatus = $('.polvor-savebar-status');
    var isDirty = false;

    /* ------------------------------------------------------------------ */
    /* Dirty state                                                         */
    /* ------------------------------------------------------------------ */

    function markDirty() {
      if (isDirty) {
        return;
      }
      isDirty = true;
      $form.addClass('is-dirty');
      $saveStatus.text(t('unsaved'));
    }

    $(window).on('beforeunload', function (e) {
      if (!isDirty) {
        return undefined;
      }
      e.preventDefault();
      e.returnValue = '';
      return '';
    });

    $form.on('submit', function () {
      isDirty = false;
    });

    $form.on('input change', 'input, select', function () {
      if ($(this).is('.polvor-post-search, .polvor-category-filter')) {
        return;
      }
      if ($(this).closest('.polvor-card, .polvor-toggle-row').length) {
        markDirty();
      }
    });

    /* ------------------------------------------------------------------ */
    /* Card helpers                                                        */
    /* ------------------------------------------------------------------ */

    function cards() {
      return $list.children('.polvor-card');
    }

    function cardData(card) {
      var $card = $(card);
      var $position = $card.find('.polvor-field-position:checked');
      return {
        enabled: $card.find('.polvor-field-enabled').is(':checked'),
        position: $position.val() || 'inicio',
        positionLabel: $position.data('label') || positions.inicio || 'Início',
        name: $.trim($card.find('.polvor-field-name').val()),
        posts: $card.find('.polvor-post-chips .polvor-chip').length,
        categories: $card.find('.polvor-field-category:checked').length,
        start: $card.find('.polvor-field-start').val(),
        end: $card.find('.polvor-field-end').val()
      };
    }

    function updateSummary($card) {
      var data = cardData($card);
      var target = [];

      if (data.posts) {
        target.push(format(t('postsCount'), data.posts));
      }
      if (data.categories) {
        target.push(format(t('categoriesCount'), data.categories));
      }

      var schedule = [];
      if (data.start) {
        schedule.push(format(t('from'), formatDate(data.start)));
      }
      if (data.end) {
        schedule.push(format(t('until'), formatDate(data.end)));
      }

      $card.find('.polvor-card-name').text(data.name || t('untitled'));
      $card.find('.polvor-card-position').text(data.positionLabel);
      $card.find('.polvor-card-target').text(target.length ? target.join(' · ') : t('allPosts'));
      $card.find('.polvor-card-schedule').text(schedule.join(' '));
      $card.attr('data-enabled', data.enabled ? '1' : '0');
      $card.attr('data-position', data.position);
      $card.toggleClass('is-disabled', !data.enabled);
    }

    function updateStats() {
      var stats = { total: 0, active: 0 };
      $.each(positions, function (key) { stats[key] = 0; });

      cards().each(function () {
        var data = cardData(this);
        stats.total += 1;
        if (data.enabled) {
          stats.active += 1;
          stats[data.position] = (stats[data.position] || 0) + 1;
        }
      });

      $.each(stats, function (key, value) {
        $('[data-stat="' + key + '"]').text(value);
      });

      $('.polvor-empty-state').prop('hidden', stats.total > 0);
      updateMoveButtons();
    }

    function updateMoveButtons() {
      var $cards = cards();
      $cards.find('.polvor-banner-up, .polvor-banner-down').prop('disabled', false);
      $cards.first().find('.polvor-banner-up').prop('disabled', true);
      $cards.last().find('.polvor-banner-down').prop('disabled', true);
    }

    function setCollapsed($card, collapsed) {
      $card.toggleClass('is-collapsed', collapsed);
      $card.find('.polvor-card-toggle').attr('aria-expanded', collapsed ? 'false' : 'true');
    }

    function focusCard($card) {
      setCollapsed($card, false);
      if ($card[0] && $card[0].scrollIntoView) {
        $card[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
      var $first = $card.find('.polvor-field-name');
      setTimeout(function () { $first.trigger('focus'); }, 250);
    }

    function nextIndex() {
      var index = parseInt($list.attr('data-next-index'), 10) || 0;
      $list.attr('data-next-index', index + 1);
      return index;
    }

    /** Rewrites name/id/for/aria-controls so a cloned card posts as a new banner. */
    function reindexCard($card, index) {
      $card.attr('data-index', index);
      $card.find('[name]').each(function () {
        this.name = this.name.replace(/\[banners\]\[[^\]]+\]/, '[banners][' + index + ']');
      });
      $card.find('[id], [for], [aria-controls]').addBack().each(function () {
        var el = this;
        ['id', 'for', 'aria-controls'].forEach(function (attr) {
          var value = el.getAttribute(attr);
          if (value && value.indexOf('polvor-b') === 0) {
            el.setAttribute(attr, value.replace(/^polvor-b[^-]+-/, 'polvor-b' + index + '-'));
          }
        });
      });
    }

    function addBanner() {
      var index = nextIndex();
      var html = template.innerHTML.replace(/__INDEX__/g, String(index));
      var $card = $($.parseHTML($.trim(html)));

      // Clear active filters so the new card is visible.
      $('.polvor-banner-search').val('');
      $('.polvor-banner-status-filter, .polvor-banner-position-filter').val('all');

      $list.append($card);
      updateSummary($card);
      cards().not($card).each(function () { setCollapsed($(this), true); });
      updateStats();
      applyFilters();
      markDirty();
      focusCard($card);
    }

    function duplicateBanner($card) {
      var $clone = $card.clone();
      // jQuery does not clone the current value of <select>/radios reliably; copy them explicitly.
      $card.find('input[type="radio"], input[type="checkbox"]').each(function (i) {
        $clone.find('input[type="radio"], input[type="checkbox"]').eq(i).prop('checked', this.checked);
      });
      reindexCard($clone, nextIndex());

      var $name = $clone.find('.polvor-field-name');
      if ($name.val()) {
        $name.val($name.val() + ' (cópia)');
      }
      $clone.find('.polvor-field-enabled').prop('checked', false);
      $clone.find('.polvor-post-results').empty().prop('hidden', true);

      $card.after($clone);
      updateSummary($clone);
      updateStats();
      applyFilters();
      markDirty();
      setCollapsed($card, true);
      focusCard($clone);
    }

    /* ------------------------------------------------------------------ */
    /* Filters                                                             */
    /* ------------------------------------------------------------------ */

    function applyFilters() {
      var query = $.trim($('.polvor-banner-search').val()).toLowerCase();
      var status = $('.polvor-banner-status-filter').val() || 'all';
      var position = $('.polvor-banner-position-filter').val() || 'all';
      var visible = 0;
      var total = 0;

      cards().each(function () {
        var $card = $(this);
        var data = cardData(this);
        var matches = true;
        total += 1;

        if (status === 'active' && !data.enabled) { matches = false; }
        if (status === 'inactive' && data.enabled) { matches = false; }
        if (position !== 'all' && data.position !== position) { matches = false; }

        if (matches && query) {
          var haystack = [
            data.name,
            $card.find('.polvor-field-link').val(),
            $card.find('.polvor-field-image').val(),
            $card.find('.polvor-post-chips .polvor-chip-label').map(function () { return $(this).text(); }).get().join(' '),
            $card.find('.polvor-field-category:checked').closest('label').find('.polvor-check-label').map(function () { return $(this).text(); }).get().join(' ')
          ].join(' ').toLowerCase();
          matches = haystack.indexOf(query) !== -1;
        }

        $card.prop('hidden', !matches);
        if (matches) {
          visible += 1;
        }
      });

      var filtering = query || status !== 'all' || position !== 'all';
      $('.polvor-banner-results').text(filtering && total ? format(t('visible'), visible, total) : '');
      $('.polvor-no-match').prop('hidden', !(filtering && total && !visible));
    }

    $('.polvor-banner-search').on('input', debounce(applyFilters, 120));
    $('.polvor-banner-status-filter, .polvor-banner-position-filter').on('change', applyFilters);

    $('.polvor-expand-visible').on('click', function () {
      cards().not('[hidden]').each(function () { setCollapsed($(this), false); });
    });

    $('.polvor-collapse-visible').on('click', function () {
      cards().each(function () { setCollapsed($(this), true); });
    });

    /* ------------------------------------------------------------------ */
    /* Card events                                                         */
    /* ------------------------------------------------------------------ */

    $('.polvor-banner-add').on('click', function (e) {
      e.preventDefault();
      addBanner();
    });

    $list.on('click', '.polvor-card-toggle', function () {
      var $card = $(this).closest('.polvor-card');
      setCollapsed($card, !$card.hasClass('is-collapsed'));
    });

    $list.on('click', '.polvor-banner-remove', function () {
      var $card = $(this).closest('.polvor-card');
      if (!window.confirm(t('confirmRemove'))) {
        return;
      }
      $card.remove();
      updateStats();
      applyFilters();
      markDirty();
    });

    $list.on('click', '.polvor-banner-duplicate', function () {
      duplicateBanner($(this).closest('.polvor-card'));
    });

    $list.on('click', '.polvor-banner-up, .polvor-banner-down', function () {
      var $btn = $(this);
      var $card = $btn.closest('.polvor-card');
      if ($btn.hasClass('polvor-banner-up')) {
        $card.prev('.polvor-card').before($card);
      } else {
        $card.next('.polvor-card').after($card);
      }
      updateMoveButtons();
      markDirty();
      if (!$btn.prop('disabled')) {
        $btn.trigger('focus');
      }
    });

    $list.on('input change', '.polvor-field-name, .polvor-field-enabled, .polvor-field-position, .polvor-field-category, .polvor-field-start, .polvor-field-end', function () {
      var $card = $(this).closest('.polvor-card');
      updateSummary($card);
      if ($(this).is('.polvor-field-enabled, .polvor-field-position')) {
        updateStats();
        applyFilters();
      }
    });

    $list.on('click', '.polvor-categories-clear', function () {
      var $card = $(this).closest('.polvor-card');
      $card.find('.polvor-field-category:checked').prop('checked', false).first().trigger('change');
      updateSummary($card);
      markDirty();
    });

    $list.on('input', '.polvor-category-filter', function () {
      var query = $.trim($(this).val()).toLowerCase();
      $(this).siblings('.polvor-checkbox-list').find('.polvor-check').each(function () {
        var label = $(this).find('.polvor-check-label').text().toLowerCase();
        $(this).prop('hidden', query !== '' && label.indexOf(query) === -1);
      });
    });

    /* ------------------------------------------------------------------ */
    /* Image picker                                                        */
    /* ------------------------------------------------------------------ */

    function setImage($card, id, url) {
      var $preview = $card.find('.polvor-image-preview');
      $preview.find('img').remove();
      $card.find('.polvor-field-image-id').val(id || '');
      $card.find('.polvor-field-image').val(url || '');

      if (url) {
        $('<img>', { src: url, alt: '', loading: 'lazy' }).prependTo($preview);
      }
      $preview.toggleClass('is-empty', !url);
      $preview.find('.polvor-image-placeholder').prop('hidden', !!url);

      var $thumb = $card.find('.polvor-card-thumb').empty();
      if (url) {
        $('<img>', { src: url, alt: '' }).appendTo($thumb);
      } else {
        $('<span class="dashicons dashicons-format-image" aria-hidden="true"></span>').appendTo($thumb);
      }
      markDirty();
    }

    $list.on('click', '.polvor-image-select', function (e) {
      e.preventDefault();
      if (!window.wp || !wp.media) {
        return;
      }
      var $card = $(this).closest('.polvor-card');
      var frame = wp.media({
        title: t('selectImage'),
        button: { text: t('useImage') },
        library: { type: 'image' },
        multiple: false
      });

      frame.on('open', function () {
        var id = parseInt($card.find('.polvor-field-image-id').val(), 10);
        if (id && wp.media.attachment) {
          var attachment = wp.media.attachment(id);
          attachment.fetch();
          frame.state().get('selection').add(attachment);
        }
      });

      frame.on('select', function () {
        var attachment = frame.state().get('selection').first().toJSON();
        var preview = attachment.sizes && attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url;
        setImage($card, attachment.id, attachment.url);
        // Use the lighter thumbnail for previews while keeping the full URL as fallback.
        $card.find('.polvor-image-preview img, .polvor-card-thumb img').attr('src', preview);
        if (!$.trim($card.find('input[name$="[alt]"]').val()) && attachment.alt) {
          $card.find('input[name$="[alt]"]').attr('placeholder', attachment.alt);
        }
      });

      frame.open();
    });

    $list.on('click', '.polvor-image-remove', function (e) {
      e.preventDefault();
      setImage($(this).closest('.polvor-card'), '', '');
    });

    $list.on('change', '.polvor-field-image', function () {
      var $card = $(this).closest('.polvor-card');
      var url = $.trim($(this).val());
      if (/^https?:\/\//i.test(url) || url === '') {
        setImage($card, '', url);
      }
    });

    /* ------------------------------------------------------------------ */
    /* Post picker (AJAX search + chips)                                   */
    /* ------------------------------------------------------------------ */

    var searchRequest = null;

    function chipFor($card, post) {
      var $chips = $card.find('.polvor-post-chips');
      if ($chips.find('.polvor-chip[data-post-id="' + post.id + '"]').length) {
        return;
      }
      var name = $card.find('.polvor-field-enabled').attr('name').replace(/\[enabled\]$/, '[posts][]');
      var $chip = $('<li class="polvor-chip" />').attr('data-post-id', post.id);
      $('<span class="polvor-chip-label" />').text(post.title).appendTo($chip);
      $('<button type="button" class="polvor-chip-remove" />')
        .attr('aria-label', format(t('removePost'), post.title))
        .append($('<span aria-hidden="true" />').html('&times;'))
        .appendTo($chip);
      $('<input type="hidden" />').attr('name', name).val(post.id).appendTo($chip);
      $chips.append($chip);
      updateSummary($card);
      markDirty();
    }

    function renderResults($card, $results, items) {
      $results.empty();
      if (!items.length) {
        $('<li class="polvor-post-result is-empty" />').text(t('noResults')).appendTo($results);
        return;
      }
      $.each(items, function (i, post) {
        var added = $card.find('.polvor-chip[data-post-id="' + post.id + '"]').length > 0;
        var $item = $('<li class="polvor-post-result" role="option" tabindex="-1" />')
          .data('post', post)
          .attr('aria-disabled', added ? 'true' : 'false');
        $('<span class="polvor-post-result-title" />').text(post.title).appendTo($item);
        var meta = ['#' + post.id, post.date];
        if (post.status) { meta.push(post.status); }
        if (added) { meta.push(t('alreadyAdded')); }
        $('<span class="polvor-post-result-meta" />').text(meta.join(' · ')).appendTo($item);
        $results.append($item);
      });
    }

    var runSearch = debounce(function ($input) {
      var $card = $input.closest('.polvor-card');
      var $results = $card.find('.polvor-post-results');
      var term = $.trim($input.val());

      if (searchRequest) {
        searchRequest.abort();
      }
      if (term.length < 2 && !/^\d+$/.test(term)) {
        $results.empty().prop('hidden', true);
        return;
      }

      $results.prop('hidden', false).empty()
        .append($('<li class="polvor-post-result is-empty" />').text(t('searching')));

      searchRequest = $.ajax({
        url: config.ajaxUrl,
        method: 'GET',
        dataType: 'json',
        data: { action: 'polvor_search_posts', nonce: config.nonce, term: term }
      }).done(function (response) {
        if (response && response.success) {
          renderResults($card, $results, response.data || []);
        } else {
          $results.empty().append($('<li class="polvor-post-result is-empty" />').text((response && response.data && response.data.message) || t('searchError')));
        }
      }).fail(function (xhr, status) {
        if (status !== 'abort') {
          $results.empty().append($('<li class="polvor-post-result is-empty" />').text(t('searchError')));
        }
      });
    }, 250);

    $list.on('input', '.polvor-post-search', function () {
      runSearch($(this));
    });

    $list.on('keydown', '.polvor-post-search', function (e) {
      var $results = $(this).closest('.polvor-card').find('.polvor-post-results');
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        $results.find('.polvor-post-result[aria-disabled="false"]').first().trigger('focus');
      } else if (e.key === 'Escape') {
        $results.prop('hidden', true);
      } else if (e.key === 'Enter') {
        e.preventDefault(); // never submit the whole form from the search box
      }
    });

    $list.on('keydown', '.polvor-post-result', function (e) {
      var $item = $(this);
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        $item.nextAll('[aria-disabled="false"]').first().trigger('focus');
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        var $prev = $item.prevAll('[aria-disabled="false"]').first();
        ($prev.length ? $prev : $item.closest('.polvor-post-picker').find('.polvor-post-search')).trigger('focus');
      } else if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        $item.trigger('click');
      } else if (e.key === 'Escape') {
        $item.closest('.polvor-post-picker').find('.polvor-post-search').trigger('focus');
        $item.parent().prop('hidden', true);
      }
    });

    $list.on('click', '.polvor-post-result', function () {
      var $item = $(this);
      var post = $item.data('post');
      if (!post || $item.attr('aria-disabled') === 'true') {
        return;
      }
      var $card = $item.closest('.polvor-card');
      chipFor($card, post);
      $item.attr('aria-disabled', 'true');
      $card.find('.polvor-post-search').val('').trigger('focus');
      $item.parent().prop('hidden', true).empty();
    });

    $list.on('click', '.polvor-chip-remove', function () {
      var $card = $(this).closest('.polvor-card');
      $(this).closest('.polvor-chip').remove();
      updateSummary($card);
      markDirty();
      $card.find('.polvor-post-search').trigger('focus');
    });

    $(document).on('click', function (e) {
      if (!$(e.target).closest('.polvor-post-picker').length) {
        $('.polvor-post-results').prop('hidden', true);
      }
    });

    /* ------------------------------------------------------------------ */
    /* Batched shortcode sync                                              */
    /* ------------------------------------------------------------------ */

    var $syncBtn = $('.polvor-sync-start');
    var $syncStatus = $('.polvor-sync-status');
    var $progressWrap = $('.polvor-sync-progress');
    var $progress = $progressWrap.find('.polvor-progress');

    function setProgress(processed, total) {
      var pct = total ? Math.round((processed / total) * 100) : 100;
      $progress.attr('aria-valuenow', pct).find('span').css('width', pct + '%');
    }

    function syncPage(page, updatedSoFar) {
      $.ajax({
        url: config.ajaxUrl,
        method: 'POST',
        dataType: 'json',
        data: { action: 'polvor_sync_batch', nonce: config.nonce, page: page }
      }).done(function (response) {
        if (!response || !response.success) {
          finishSync((response && response.data && response.data.message) || t('syncError'), true);
          return;
        }
        var data = response.data;
        var updated = updatedSoFar + (data.updated || 0);
        setProgress(data.processed, data.total);

        if (data.done) {
          finishSync(format(t('syncDone'), data.total, updated), false);
        } else {
          $syncStatus.text(format(t('syncRunning'), data.processed, data.total));
          syncPage(page + 1, updated);
        }
      }).fail(function (xhr) {
        var message = xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message;
        finishSync(message || t('syncError'), true);
      });
    }

    function finishSync(message, isError) {
      $syncBtn.prop('disabled', false).removeClass('is-busy');
      $syncStatus.text(message).toggleClass('is-error', isError).toggleClass('is-success', !isError);
    }

    $syncBtn.on('click', function () {
      $syncBtn.prop('disabled', true).addClass('is-busy');
      $syncStatus.removeClass('is-error is-success').text(format(t('syncRunning'), 0, '…'));
      $progressWrap.prop('hidden', false);
      setProgress(0, 1);
      syncPage(1, 0);
    });

    /* ------------------------------------------------------------------ */
    /* Init                                                                */
    /* ------------------------------------------------------------------ */

    cards().each(function () { updateSummary($(this)); });
    updateStats();
    applyFilters();
  });
})(jQuery);
