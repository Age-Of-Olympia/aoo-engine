<?php


?><span style="font-size: 11px; font-weight: bold;">Zone :</span>
<div style="display: flex; gap: 5px; align-items: center; flex-wrap: wrap;">
    <span style="font-size: 10px;">Début</span>
    x<input type="text" style="width: 40px; padding: 2px;" id="zone-params-begin-x" />
    y<input type="text" style="width: 40px; padding: 2px;" id="zone-params-begin-y" />
    <span style="font-size: 10px;">Fin</span>
    x<input type="text" style="width: 40px; padding: 2px;" id="zone-params-end-x" />
    y<input type="text" style="width: 40px; padding: 2px;" id="zone-params-end-y" />
    <button id="zone-apply" style="padding: 4px 8px; font-size: 11px;">Appliquer</button>
</div>


<script>
$(document).ready(function(){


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

         // A zone changes many cells at once: the number first, a warning for the eraser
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



