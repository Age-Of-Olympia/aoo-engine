/* The board after an edit, at the same scroll: the new board has the same
   size (zoom included, tiled.php), so the view does not jump */
/* What the server says after a paint: shown unless it only names the layer */
var TILED_PLAIN_ANSWER = /^(tiles|elements|marks|triggers|dialogs|matière|route|ombre|foregrounds \(\d+ morceaux\)|((plante|ressource|bâtiment|dieu) #\d+\s*)+)$/;
function showTiledMessage(answer){
  var text = $('<div>').html(answer || '').text().trim();
  if (text === '' || TILED_PLAIN_ANSWER.test(text)) {
    return;
  }
  var box = document.getElementById('ajax-data');
  $(box).find('.tiled-message').remove();
  $('<div class="tiled-message">').text(text).appendTo(box);
  box.classList.add('has-content');
}

/* Palette search: the thumbnails whose name holds every word typed, accents
   aside; the sections with a match open, the others hide */
function filterPalette(query){
  var fold = function (text) { return (text || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); };
  var words = fold(query).split(/[\s_-]+/).filter(Boolean);
  var $sidebar = $('.tool-sidebar');
  var shown = 0;
  $sidebar.find('img.map').each(function () {
    var name = fold([$(this).data('name'), $(this).data('element'), this.title].join(' ').replace(/_/g, ' '));
    var match = words.every(function (word) { return name.indexOf(word) !== -1; });
    $(this).toggleClass('palette-hidden', words.length > 0 && !match);
    shown += match ? 1 : 0;
  });
  $sidebar.find('details').each(function () {
    if (!this.dataset.openBefore) { this.dataset.openBefore = this.open ? '1' : '0'; }
    var hasMatch = $(this).find('img.map:not(.palette-hidden)').length > 0;
    $(this).toggleClass('palette-hidden', words.length > 0 && !hasMatch);
    this.open = words.length > 0 ? hasMatch : this.dataset.openBefore === '1';
    if (words.length === 0) { delete this.dataset.openBefore; }
  });
  $('#palette-search-empty').prop('hidden', words.length === 0 || shown > 0);
}
$(document).on('input', '#palette-search', function () { filterPalette(this.value); });

function replaceBoard(viewHtml){
  var container = document.getElementById('map-view-container');
  var left = container.scrollLeft, top = container.scrollTop;
  $(container).html(viewHtml);
  container.scrollLeft = left;
  container.scrollTop = top;
}

function selectPreviousTool($customCursor){
  let selectedTool = getParameterByName('selectedTool');

  if (selectedTool) {
    $('.map').filter(function() {

      return $(this).data('name') === selectedTool;
    }).each(function() {
      $(this).addClass('selected').css('border', '1px solid red');

      /* La figure entière (data-figure) quand l'outil en porte une —
         même curseur d'objet que le clic sur la palette. */
      var $cursor = window.tiledShowCursorFor ? window.tiledShowCursorFor($(this)) : $customCursor.attr('src', $(this).attr('src')).show();

      $('body').on('mousemove', function(e) {
        $cursor.css({
          left: e.pageX - 25 +'px',
          top: e.pageY - 25+'px'
        });
      });


      var $paramsField = $('#' + $(this).data('type') + '-params');

      if($paramsField != null){

        let selectedParams = getParameterByName('selectedParams');

        $paramsField.val(selectedParams);
      }
    });
  }

}

function getParameterByName(name, url = window.location.href) {
  name = name.replace(/[\[\]]/g, '\\$&');
  let regex = new RegExp('[?&]' + name + '(=([^&#]*)|&|#|$)'),
      results = regex.exec(url);
  if (!results) return null;
  if (!results[2]) return '';
  return decodeURIComponent(results[2].replace(/\+/g, ' '));
}

function setZoneBeginCoords(x,y){
  $("#zone-params-begin-x").val(x);
  $("#zone-params-begin-y").val(y);
}

function setZoneEndCoords(x,y){
  $("#zone-params-end-x").val(x);
  $("#zone-params-end-y").val(y);
}

function validateZoneData(zoneData) {
  var integerRegex = /^-?\d+$/;

  for (var key in zoneData) {
    var value = zoneData[key];
    if (value === '' || !integerRegex.test(value)) {
      return false;
    }
  }
  return true;
}


function retrieveCaseData(coords){
  $.ajax({
    type: "POST",
    url: 'tiled.php',
    data: {
      'coords':coords,
      'type':'info',
      'src':1
    }, // serializes the form's elements.
    success: function(response)
    {
      displayInfo($('<div>').html(response).find('#tile-info').html());
    }
  });
}

$(document).ready(function(){
  const infoModal = document.getElementById('tile-info');
  bindModalButton(infoModal);

});

/* Entoure les cases d'un objet sur le damier de l'éditeur.
 *
 * L'emprise d'un décor n'était visible nulle part : on posait et on effaçait
 * des morceaux sans jamais voir l'objet. Les cases posées prennent un
 * liseré, celles où il MANQUE un morceau un liseré d'alerte — on voit donc
 * la figure ET son trou.
 */
function outlineObject(cells, missing){

  $('.scenery-outline, .scenery-hole').removeClass('scenery-outline scenery-hole');

  cells.forEach(function(c){
    $('.case[data-coords="' + c + '"]').addClass('scenery-outline');
  });

  missing.forEach(function(c){
    $('.case[data-coords="' + c + '"]').addClass('scenery-hole');
  });
}

//Display information with magnifying glass icon
function displayInfo(infosJson){
  
  let displayDiv = $("#info-display");

  let data = JSON.parse(infosJson);

  displayDiv.empty();

  
  data.forEach((item, index) => {
      let params = item.params ? item.params : "N/A";
      /* L'ombre se retire CRAN PAR CRAN : elle se pose ainsi (re-cliquer
         fonce), elle doit se defaire ainsi. Le bouton le dit, sans quoi on
         croirait effacer toute l'ombre d'un coup. */
      let label = item.type === 'ombre' ? 'Éclaircir' : 'Supprimer';
      let line;

      /* La ligne « objet » parle de la FIGURE, pas de la case : elle porte
         donc ses propres gestes — compléter ce qui manque, ou retirer
         l'objet entier. Supprimer la case d'un géant retire de toute façon
         le géant entier (erase_case.php) ; le bouton le dit. */
      if(item.type === 'objet'){
          /* On ENTOURE l'objet sur la carte : son emprise était invisible,
             on ne voyait que des morceaux épars. Les cases où il manque un
             morceau sont marquées différemment — c'est le trou qu'on vient
             réparer. */
          outlineObject(item.objectCells || [], item.objectMissing || []);

          var manque = (item.objectMissing || []).length;

          line = `
          <div class="info-row info-row--objet" data-index="${index}">
              <span><strong>Objet :</strong> ${item.name}<br /><em>${params}</em></span>
              ${manque ? `<button class="object-complete-btn" data-coord-id="${item.coords_id}" data-name="${item.objectPiece || ''}">Compléter (${manque})</button>` : ''}
          </div>
          `;
      }
      else {
          line = `
          <div class="info-row" data-index="${index}">
              <span>Type: ${item.type}, Name: ${item.name}, Params: ${params}</span>
              <button class="delete-btn" data-coord-id="${item.coords_id}"  data-type="${item.type}">${label}</button>
          </div>
          `;
      }

      displayDiv.append(line); 
  });
  
  
  const infoModal = document.getElementById('tile-info');
  //$('#info-modal').fadeIn();
  showModal(infoModal);
}


/* « Compléter » : repose les morceaux manquants d'une figure tronquée.
   Un clic là où il fallait auparavant replacer chaque morceau à la main —
   et se souvenir de la découpe. */
$(document).off('click.objectComplete').on('click.objectComplete', '.object-complete-btn', function () {

  var $btn = $(this);
  $btn.prop('disabled', true);

  $.post('tiled.php', {
    'coords': window.tiledInspectedCoords || '',
    'coord-id': $btn.data('coord-id'),
    'type': 'object_complete',
    'src': $btn.data('name')
  }, function (data) {
    $btn.replaceWith($('<span>').text($('<div>').html(data).text()));
    $.get('tiled.php', {view_only: 1}, replaceBoard);
  });
});

//Delete button on "info" modal
$(document).on("click", ".delete-btn", function () {
  // Remember current selection
  var $selected = $('.map.selected');
  var selectedToolName = $selected.data('name');
  var selectedToolSrc = $selected.attr('src');
  var selectedParams = $selected.data('params') ? $('#' + $selected.data('type') + '-params').val() : '';

  var deleteData = {
    'delete': 1,
    'coord-id': $(this).data("coord-id"),
    'type': $(this).data("type")
  };

  $.ajax({
    type: "POST",
    url: 'tiled.php',
    data: deleteData,
    success: function(response)
    {
      /* A refused erase says WHY (protected building…) and offers the
         override: the animator confirms, the same request leaves with
         force=1 — no detour through the admin panel. */
      var notice = $('<div>').html(response).find('.erase-notice').first().text();
      if(notice && typeof aooConfirm === 'function'){
        aooConfirm(notice + ' — supprimer quand même ?').then(function(ok){
          if(!ok){
            return;
          }
          deleteData.force = 1;
          $.post('tiled.php', deleteData, function(){
            $.get('tiled.php', {'view_only': 1}, function(viewHtml){
              replaceBoard(viewHtml);
            });
          });
        });
      }

      // Reload only the map view
      $.ajax({
        type: "GET",
        url: 'tiled.php',
        data: {'view_only': 1},
        success: function(viewHtml) {
          replaceBoard(viewHtml);
          // Close the modal
          const infoModal = document.getElementById('tile-info');
          if(infoModal) {
            infoModal.style.display = 'none';
          }

          // Reselect tool if there was one
          if(selectedToolName) {
            $('.map').filter(function() {
              return $(this).data('name') === selectedToolName;
            }).each(function() {
              $(this).addClass('selected').css('border', '1px solid red');
              var $customCursor = $('.custom-cursor');
              $customCursor.attr('src', selectedToolSrc).show();
              window.tiledApplyRotation();

              // Rebind mousemove handler for cursor tracking
              $('body').off('mousemove.customcursor').on('mousemove.customcursor', function(e) {
                $customCursor.css({
                  left: e.pageX - 25 +'px',
                  top: e.pageY - 25+'px'
                });
              });

              if(selectedParams) {
                $('#' + $(this).data('type') + '-params').val(selectedParams);
              }
            });
          }
        }
      });
    }
  });
});

$(document).ready(function(){


  $('img').each(function(e){

      $(this).attr('title', $(this).data('name'));
  });


  var $customCursor = $('<img>', {
      class: 'custom-cursor',
      src: $('.map').attr('src')
  }).appendTo('body').hide();

  /* Le curseur d'OBJET : la figure entière, à l'échelle de la carte.
     Le curseur simple est une image de 50×50 ; il ne pouvait montrer qu'un
     morceau, si bien qu'on posait un fort de quatorze cases en ne voyant
     qu'un pan de mur. Celui-ci reconstruit la figure depuis les données que
     la palette porte (data-figure). */
  var $objectCursor = $('<div>', { class: 'custom-cursor custom-cursor--object' })
      .appendTo('body').hide();

  /* Montre la figure de l'outil choisi, ou l'image simple à défaut. */
  window.tiledShowCursorFor = function ($tool) {

      var figure = $tool.attr('data-figure');

      if (!figure) {
          $objectCursor.hide().empty();
          $customCursor.attr('src', $tool.attr('src') || $tool.find('img').first().attr('src') || '').show();
          return $customCursor;
      }

      var f;
      try { f = JSON.parse(figure); } catch (e) { f = null; }

      if (!f || (!f.img && (!f.cells || !f.cells.length))) {
          $objectCursor.hide().empty();
          $customCursor.attr('src', $tool.find('img').first().attr('src') || '').show();
          return $customCursor;
      }

      var CELL = 50;
      var html = '';

      if (f.img) {
          /* Un seul sprite couvrant toute l'emprise (bâtiments) : étiré sur
             la figure, là où un décor arrive en morceaux par case. */
          html = '<img src="' + f.img + '" style="position:absolute;left:0;top:0;width:'
              + (f.w * CELL) + 'px;height:' + (f.h * CELL) + 'px;" alt="" />';
      }
      else f.cells.forEach(function (c) {
          html += '<img src="' + c.u + '" style="position:absolute;width:' + CELL + 'px;height:' + CELL
                + 'px;left:' + (c.x * CELL) + 'px;top:' + (c.y * CELL) + 'px;" alt="" />';
      });

      $customCursor.hide();
      $objectCursor
          .css({ width: (f.w * CELL) + 'px', height: (f.h * CELL) + 'px' })
          .html(html)
          .show();

      return $objectCursor;
  };


  /* Turn what is about to be placed: the mouse wheel, once a tile or an
     element is selected, steps the angle by a quarter turn and turns the
     cursor with it. The angle goes with the placement and resets when
     another tool is picked. The listener is registered natively: a
     document-level wheel listener is passive in Chrome, and jQuery
     could not cancel the page scroll. */
  window.tiledRotation = 0;
  window.tiledApplyRotation = function () {
      $('.custom-cursor').css('transform', window.tiledRotation ? 'rotate(' + window.tiledRotation + 'deg)' : '');
  };
  document.addEventListener('wheel', function (e) {
      var $selected = $('.selected');
      var type = $selected.data('type');
      // Over the board only, and Ctrl + wheel stays the zoom
      if (!$selected.length || (type !== 'tiles' && type !== 'elements') || e.ctrlKey || !e.target.closest('#map-view-container')) {
          return;
      }
      e.preventDefault();
      window.tiledRotation = (window.tiledRotation + (e.deltaY > 0 ? 90 : 270)) % 360;
      window.tiledApplyRotation();
  }, { passive: false });

  selectPreviousTool($customCursor);


  // Use event delegation so it works with dynamically loaded map content
  $(document).on('contextmenu', '.case', function(e) {
    e.preventDefault();

    var coords = $(this).data('coords');

    var coordsFull = $(this).data('coords-full');

    let [x, y] = coords.split(',');

    // show coords button in separate admin container
    $('#admin-coords').html('<button id="admin-coords-close" title="Fermer">✕</button><div id="case-coords"><button OnClick="copyToClipboard(this);">'+coordsFull+'</button><br>'+
        '<button onclick="teleport(\'' +coords + '\')">TP</button><br>'+
        '<button OnClick="setZoneBeginCoords('+x+','+y+');" title="Debut de zone"><span class="ra ra-overhead"/></button>' +
        '<button OnClick="setZoneEndCoords('+x+','+y+');" title="Fin de zone"><span class="ra ra-underhand"/></button></div>');

    // Rebind close button
    $('#admin-coords-close').off('click').on('click', function(e) {
        e.stopPropagation();
        $('#admin-coords').html('');
    });


  });

  // Use event delegation so it works with dynamically loaded map content
  $(document).on('click', '.case', function(e){

      // Block clicks if tutorial overlay is in blocking mode
      if ($('#tutorial-overlay').hasClass('blocking')) {
          return false;
      }

      var $selected = $('.selected');

      if(!$selected[0]){
        teleport($(this).data('coords'));

        return false;

      }else if( $selected.hasClass('select-name') && $selected.data('name') === 'info'){
          /* Les gestes d'OBJET du panneau (compléter) rejouent sur la même
             case : on retient ses coordonnées, la modale n'en garde pas. */
          window.tiledInspectedCoords = $(this).data('coords');
          retrieveCaseData($(this).data('coords'));
          return false;
      }

      var src = $selected.attr('src');

      var params = '';

      if($selected.hasClass('ele')){

          src = $selected.data('element');
      }

      if($selected.hasClass('select-name')){

          src = $selected.data('name');
      }

      if($selected.data('params') != null){

          params = $('#'+ $selected.data('type') +'-params').val();
      }


      /* The biome brush repaints the whole biome: asked once per click,
         the click replayed once accepted */
      if ($selected.data('type') === 'biome_brush' && !window.tiledBrushConfirmed) {
          var $cell = $(this);
          aooConfirm('Repeindre tout le biome de cette case sur ce niveau ? Le pinceau remplace le sol posé à la main dans ce biome.').then(function (ok) {
              if (ok) {
                  window.tiledBrushConfirmed = true;
                  $cell.trigger('click');
              }
          });
          return false;
      }
      window.tiledBrushConfirmed = false;

      // Store current selection before AJAX
      var selectedToolName = $selected.data('name');
      var selectedToolSrc = $selected.attr('src');

      $.ajax({
          type: "POST",
          url: 'tiled.php',
          data: {
            'coords':$(this).data('coords'),
            'type':$selected.data('type'),
            'src':src,
            'params':params,
            'rotation':window.tiledRotation
          }, // serializes the form's elements.
          success: function(data)
          {
            showTiledMessage(data);
            // Reload only the map view instead of the entire page
            $.ajax({
              type: "GET",
              url: 'tiled.php',
              data: {
                'view_only': 1,
                'selectedTool': selectedToolName,
                'selectedParams': params
              },
              success: function(viewHtml) {
                replaceBoard(viewHtml);

                // Reselect the tool after map reload
                $('.map').filter(function() {
                  return $(this).data('name') === selectedToolName;
                }).each(function() {
                  $(this).addClass('selected').css('border', '1px solid red');

                  // Update cursor and rebind mousemove
                  var $customCursor = $('.custom-cursor');
                  $customCursor.attr('src', selectedToolSrc).show();

                  // Rebind mousemove handler for cursor tracking
                  $('body').off('mousemove.customcursor').on('mousemove.customcursor', function(e) {
                    $customCursor.css({
                      left: e.pageX - 25 +'px',
                      top: e.pageY - 25+'px'
                    });
                  });

                  // Restore params if any
                  var $paramsField = $('#' + $(this).data('type') + '-params');
                  if($paramsField.length && params) {
                    $paramsField.val(params);
                  }
                });
              }
            });
          }
      });
  });

  $('.map').click(function(e){
      if (!$(this).hasClass('selected')) {

        var $paramsField = $('#' + $(this).data('type') + '-params');

        if ($(this).data('params')) {

          let params = $(this).data('params');

          // Only set default params if field is empty - preserve user input
          if($paramsField.val() == ''){
              $paramsField.val(params);
          }

          // Only focus on desktop to avoid unwanted scrolling on mobile
          if (window.innerWidth > 768) {
            $paramsField.focus().select();
          }
        }
        else{
          // Only clear field if it's empty - preserve user input for tools without default params
          if($paramsField.val() == ''){
            $paramsField.val('');
          }
        }

        $('.map').removeClass('selected').css('border', '0px');
        $(this).addClass('selected').css('border', '1px solid red');
        window.tiledRotation = 0;
        window.tiledApplyRotation();


        // Position de l'image sur la page
        var offsetX = e.offsetX - 25; // 25 pour centrer l'image (50/2)
        var offsetY = e.offsetY - 25; // 25 pour centrer l'image (50/2)

        $customCursor.css({
            left: e.pageX + offsetX + 'px',
            top: e.pageY + offsetY + 'px'
        });

        /* La figure entière suit le pointeur : on voit ce qu'on va poser. */
        var $cursor = window.tiledShowCursorFor($(this));

        $cursor.css({ left: e.pageX + offsetX + 'px', top: e.pageY + offsetY + 'px' });

          $('body').on('mousemove', function(e) {
              $cursor.css({
                  left: e.pageX - 25 +'px',
                  top: e.pageY - 25+'px'
              });
          });

      } else{
        $(this).removeClass('selected').css('border', '0px');
      }
  });


  /* The brush stays until Escape or a click on the chosen tool again:
     opening a palette section or typing a setting keeps it */
  $(document).on('keydown', function(e) {
      if (e.key === 'Escape') {
          $customCursor.hide();
          $('.custom-cursor--object').hide().empty();
          $('body').off('mousemove');
          $('.map').removeClass('selected').css('border', '0px');
      }
  });

});