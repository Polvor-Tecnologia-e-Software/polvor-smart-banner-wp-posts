(function ($) {
  function bindUploader(container) {
    container.on('click', '.polvor-banner-upload', function (e) {
      e.preventDefault();

      var button = $(this);
      var wrapper = button.closest('.polvor-banner-fields');
      var input = wrapper.find('.polvor-banner-image-url');
      var preview = wrapper.find('.polvor-banner-preview');

      var frame = wp.media({
        title: 'Selecionar imagem',
        button: { text: 'Usar imagem' },
        multiple: false
      });

      frame.on('select', function () {
        var attachment = frame.state().get('selection').first().toJSON();
        input.val(attachment.url).trigger('change');
        if (preview.length === 0) {
          preview = $('<div class="polvor-banner-preview" />').appendTo(wrapper.find('.polvor-banner-image'));
        }
        preview.html('<img src="' + attachment.url + '" alt="" />');
      });

      frame.open();
    });
  }

  function selectedTextsFromCheckboxes(card, selector) {
    return card.find(selector + ':checked').map(function () {
      return $(this).closest('label').find('.polvor-checkbox-label').text().trim();
    }).get();
  }

  function updateTargets(card) {
    var posts = selectedTextsFromCheckboxes(card, '.polvor-post-checkbox');
    var categories = selectedTextsFromCheckboxes(card, '.polvor-category-checkbox');

    var enabled = card.find('.polvor-enabled-checkbox').is(':checked');
    var positionValue = card.find('.polvor-position-select').val() || 'inicio';
    var selectedPosition = card.find('.polvor-position-select option:selected').text().trim() || 'Inicio';
    var postsText = posts.length ? posts.join(', ') : 'Todos os posts';
    var categoriesText = categories.length ? categories.join(', ') : 'Todas as categorias';

    card.find('.polvor-target-posts').text(postsText);
    card.find('.polvor-target-categories').text(categoriesText);
    card.find('.polvor-summary-status').text(enabled ? 'Ativo' : 'Inativo');
    card.find('.polvor-summary-position').text(selectedPosition);
    card.find('.polvor-summary-posts').text(posts.length ? posts.length + ' post(s)' : 'Todos os posts');
    card.find('.polvor-summary-categories').text(categories.length ? categories.length + ' categoria(s)' : 'Todas as categorias');
    card.attr('data-enabled', enabled ? '1' : '0');
    card.attr('data-position', positionValue);
  }

  function toggleCard(card) {
    var collapsed = card.hasClass('is-collapsed');
    setCardCollapsed(card, !collapsed);
  }

  function setCardCollapsed(card, collapsed) {
    card.toggleClass('is-collapsed', collapsed);
    card.find('.polvor-banner-toggle')
      .text(collapsed ? 'Expandir' : 'Recolher')
      .attr('aria-expanded', collapsed ? 'false' : 'true');
  }

  function collapseAllCards(list) {
    list.find('.polvor-banner-card[data-template="false"]').each(function () {
      setCardCollapsed($(this), true);
    });
  }

  function focusCardForEditing(list, card) {
    if (!card.length) {
      return;
    }

    collapseAllCards(list);
    setCardCollapsed(card, false);

    if (card[0] && typeof card[0].scrollIntoView === 'function') {
      card[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  function filterCheckboxList(input) {
    var query = input.val().toLowerCase().trim();
    var list = input.closest('.polvor-select-panel').find('.polvor-checkbox-list').first();

    list.find('.polvor-checkbox').each(function () {
      var item = $(this);
      var label = item.find('.polvor-checkbox-label').text().toLowerCase();
      item.toggle(query === '' || label.indexOf(query) !== -1);
    });
  }

  function setPanelSelection(button, shouldCheck) {
    var panel = button.closest('.polvor-select-panel');
    panel.find('input[type="checkbox"]').prop('checked', shouldCheck).trigger('change');
  }

  function addBanner(list) {
    var template = list.find('.polvor-banner-card[data-template="true"]').first();
    var index = parseInt(list.data('nextIndex'), 10) || 0;

    var html = template.prop('outerHTML');
    html = html.replace(/__INDEX__/g, index);
    var card = $(html);

    card.attr('data-template', 'false');
    card.attr('data-banner-index', index);
    card.removeAttr('style');
    card.removeClass('polvor-banner-template');

    list.data('nextIndex', index + 1);
    template.before(card);

    updateTargets(card);
    focusCardForEditing(list, card);
  }

  function removeBanner(button) {
    var card = button.closest('.polvor-banner-card');
    card.remove();
  }

  function cardMatchesFilters(card, searchValue, statusValue, positionValue) {
    var enabled = card.attr('data-enabled') === '1';
    var cardPosition = card.attr('data-position') || 'inicio';
    var statusMatches = statusValue === 'all' || (statusValue === 'active' && enabled) || (statusValue === 'inactive' && !enabled);
    var positionMatches = positionValue === 'all' || cardPosition === positionValue;

    if (!statusMatches || !positionMatches) {
      return false;
    }

    if (!searchValue) {
      return true;
    }

    var haystack = [
      card.find('.polvor-summary-position').text(),
      card.find('.polvor-target-posts').text(),
      card.find('.polvor-target-categories').text(),
      card.find('.polvor-banner-image-url').val(),
      card.find('input[type="url"]').val()
    ].join(' ').toLowerCase();

    return haystack.indexOf(searchValue) !== -1;
  }

  function applyBannerFilters(list) {
    var searchValue = $('.polvor-banner-search').val().toLowerCase().trim();
    var statusValue = $('.polvor-banner-status-filter').val() || 'all';
    var positionValue = $('.polvor-banner-position-filter').val() || 'all';
    var visibleCount = 0;

    list.find('.polvor-banner-card[data-template="false"]').each(function () {
      var card = $(this);
      var matches = cardMatchesFilters(card, searchValue, statusValue, positionValue);
      card.toggle(matches);
      if (matches) {
        visibleCount += 1;
      }
    });

    $('.polvor-banner-results').text(visibleCount + ' banner(s) visivel(is)');
  }

  function setCollapseOnVisibleCards(list, collapsed) {
    list.find('.polvor-banner-card[data-template="false"]:visible').each(function () {
      setCardCollapsed($(this), collapsed);
    });
  }

  $(function () {
    var list = $('.polvor-banner-list');
    if (!list.length) {
      return;
    }

    bindUploader(list);

    list.on('click', '.polvor-banner-remove', function (e) {
      e.preventDefault();
      removeBanner($(this));
      applyBannerFilters(list);
    });

    list.on('change', '.polvor-post-checkbox, .polvor-category-checkbox', function () {
      var card = $(this).closest('.polvor-banner-card');
      updateTargets(card);
      applyBannerFilters(list);
    });

    list.on('change', '.polvor-enabled-checkbox, .polvor-position-select', function () {
      var card = $(this).closest('.polvor-banner-card');
      updateTargets(card);
      applyBannerFilters(list);
    });

    list.on('input change', '.polvor-banner-image-url, input[type="url"]', function () {
      var card = $(this).closest('.polvor-banner-card');
      updateTargets(card);
      applyBannerFilters(list);
    });

    list.on('click', '.polvor-banner-toggle', function (e) {
      e.preventDefault();
      var card = $(this).closest('.polvor-banner-card');
      var shouldExpand = card.hasClass('is-collapsed');

      if (shouldExpand) {
        focusCardForEditing(list, card);
        return;
      }

      toggleCard(card);
    });

    list.on('input', '.polvor-filter-input', function () {
      filterCheckboxList($(this));
    });

    list.on('click', '.polvor-select-all', function (e) {
      e.preventDefault();
      setPanelSelection($(this), true);
    });

    list.on('click', '.polvor-select-none', function (e) {
      e.preventDefault();
      setPanelSelection($(this), false);
    });

    $('.polvor-banner-add').on('click', function (e) {
      e.preventDefault();
      addBanner(list);
      applyBannerFilters(list);
    });

    $('.polvor-banner-search, .polvor-banner-status-filter, .polvor-banner-position-filter').on('input change', function () {
      applyBannerFilters(list);
    });

    $('.polvor-expand-visible').on('click', function (e) {
      e.preventDefault();
      setCollapseOnVisibleCards(list, false);
    });

    $('.polvor-collapse-visible').on('click', function (e) {
      e.preventDefault();
      setCollapseOnVisibleCards(list, true);
    });

    $('.polvor-active-list').on('click', '.polvor-active-edit', function (e) {
      e.preventDefault();

      var bannerIndex = String($(this).data('bannerIndex'));
      var card = list.find('.polvor-banner-card[data-template="false"][data-banner-index="' + bannerIndex + '"]').first();
      focusCardForEditing(list, card);
    });

    list.find('.polvor-banner-card[data-template="false"]').each(function () {
      var card = $(this);
      updateTargets(card);
      setCardCollapsed(card, true);
    });

    if (!list.find('.polvor-banner-card[data-template="false"]').length) {
      addBanner(list);
    }

    applyBannerFilters(list);
  });
})(jQuery);
