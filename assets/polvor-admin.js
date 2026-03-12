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
    var selectedPosition = card.find('.polvor-position-select option:selected').text().trim() || 'Inicio';
    var postsText = posts.length ? posts.join(', ') : 'Todos os posts';
    var categoriesText = categories.length ? categories.join(', ') : 'Todas as categorias';

    card.find('.polvor-target-posts').text(postsText);
    card.find('.polvor-target-categories').text(categoriesText);
    card.find('.polvor-summary-status').text(enabled ? 'Ativo' : 'Inativo');
    card.find('.polvor-summary-position').text(selectedPosition);
    card.find('.polvor-summary-posts').text(posts.length ? posts.length + ' post(s)' : 'Todos os posts');
    card.find('.polvor-summary-categories').text(categories.length ? categories.length + ' categoria(s)' : 'Todas as categorias');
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

  $(function () {
    var list = $('.polvor-banner-list');
    if (!list.length) {
      return;
    }

    bindUploader(list);

    list.on('click', '.polvor-banner-remove', function (e) {
      e.preventDefault();
      removeBanner($(this));
    });

    list.on('change', '.polvor-post-checkbox, .polvor-category-checkbox', function () {
      var card = $(this).closest('.polvor-banner-card');
      updateTargets(card);
    });

    list.on('change', '.polvor-enabled-checkbox, .polvor-position-select', function () {
      var card = $(this).closest('.polvor-banner-card');
      updateTargets(card);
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
    });
  });
})(jQuery);
