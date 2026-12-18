<?php


?><div style="display: flex; gap: 4px; align-items: center; flex-wrap: wrap;" title="L'outil choisi s'applique à toutes les cases du rectangle. Ou Maj + glisser sur le damier.">
    <strong style="font-size: 11px;">Zone</strong>
    <input type="text" style="width: 34px; padding: 2px;" id="zone-params-begin-x" placeholder="x" aria-label="x du début" />
    <input type="text" style="width: 34px; padding: 2px;" id="zone-params-begin-y" placeholder="y" aria-label="y du début" />
    →
    <input type="text" style="width: 34px; padding: 2px;" id="zone-params-end-x" placeholder="x" aria-label="x de la fin" />
    <input type="text" style="width: 34px; padding: 2px;" id="zone-params-end-y" placeholder="y" aria-label="y de la fin" />
    <button id="zone-apply" style="padding: 4px 8px; font-size: 11px;">Appliquer</button>
    <span style="font-size: 10px; opacity: 0.8;">ou Maj + glisser</span>
</div>


<script>
$(document).ready(function(){

   /* Shift + drag on the board picks the zone: the cells light up, the four
      fields fill in, and the zone applies the chosen tool (after its question) */
   var zoneStart = null;
   var swallowClick = false;
   var pick = function (a, b) {
     var x1 = Math.min(a[0], b[0]), x2 = Math.max(a[0], b[0]), y1 = Math.min(a[1], b[1]), y2 = Math.max(a[1], b[1]);
     $('#map-view-container .case[data-coords]').each(function () {
       var c = String($(this).data('coords')).split(',').map(Number);
       this.classList.toggle('zone-pick', c[0] >= x1 && c[0] <= x2 && c[1] >= y1 && c[1] <= y2);
     });
     return [x1, y1, x2, y2];
   };
   var at = function (cell) { return String($(cell).data('coords')).split(',').map(Number); };
   $(document).on('mousedown', '#map-view-container .case[data-coords]', function (e) {
     if (!e.shiftKey || e.button !== 0) { return; }
     e.preventDefault();
     zoneStart = at(this);
     pick(zoneStart, zoneStart);
   });
   $(document).on('mouseover', '#map-view-container .case[data-coords]', function () {
     if (zoneStart) { pick(zoneStart, at(this)); }
   });
   $(document).on('mouseup', function (e) {
     if (!zoneStart) { return; }
     var cell = $(e.target).closest('.case[data-coords]');
     var box = pick(zoneStart, cell.length ? at(cell) : zoneStart);
     zoneStart = null;
     swallowClick = true;
     $('#zone-params-begin-x').val(box[0]); $('#zone-params-begin-y').val(box[1]);
     $('#zone-params-end-x').val(box[2]); $('#zone-params-end-y').val(box[3]);
     $('#zone-apply').trigger('click');
     setTimeout(function () { $('.case.zone-pick').removeClass('zone-pick'); }, 400);
   });
   /* The click that ends a drag paints nothing on its own */
   document.addEventListener('click', function (e) {
     if (swallowClick && e.target.closest && e.target.closest('#map-view-container')) {
       e.stopImmediatePropagation();
       e.preventDefault();
     }
     swallowClick = false;
   }, true);


   $("#zone-apply").click(function(e){
       var $selected = $(".selected");
       if(!$selected[0]){
          aooAlert("Choisissez d'abord un outil dans la palette, puis appliquez-le à la zone.");         
       }else{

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

         var zoneData = {  beginX : $("#zone-params-begin-x").val(),
           beginY : $("#zone-params-begin-y").val(),
           endX : $("#zone-params-end-x").val(),
           endY : $("#zone-params-end-y").val()
         };

         if (!validateZoneData(zoneData)) {
            aooAlert("Indiquez les quatre coordonnées en nombres entiers.");
            return ;
         }

         /* A zone changes many cells at once: the number first, a warning for the eraser */
         var cells = (Math.abs(zoneData.endX - zoneData.beginX) + 1) * (Math.abs(zoneData.endY - zoneData.beginY) + 1);
         var question = $selected.data('type') === 'eraser'
           ? 'Vider entièrement ' + cells + ' case(s) (sol, éléments, matières, plantes, routes…) ?'
           : 'Appliquer « ' + ($selected.data('name') || src) + ' » à ' + cells + ' case(s) ?';
         aooConfirm(question).then(function (ok) {
           if (!ok) {
             return;
           }
         $.ajax({
           type: "POST",
           url: 'tiled.php',
           data: {
             'zone': zoneData,
             'type':$selected.data('type'),
             'src':src,
             'params':params
           }, // serializes the form's elements.
           success: function(data)
           {
              document.location = 'tiled.php?selectedTool=' + encodeURIComponent($selected.data('name') || '') + '&selectedParams=' + encodeURIComponent(params);
           }
         });
         });


       }
       
   });
});
</script>
</div>



