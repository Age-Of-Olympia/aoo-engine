// Shared admin tools for both tiled editor and main game view

function teleport(coords){
    aooConfirm('Téléporter vers ' + coords + ' ?').then(function(ok){
        if(!ok){
            return;
        }
        doTeleport(coords);
    });
}

function doTeleport(coords){

    $.ajax({
        type: "POST",
        url: 'tiled.php',
        data: {
            'coords': coords,
            'type': 'tp',
            'src': 1,
            /* From the game board the biome effects apply; the Tiled editor moves silently */
            'events': $('#map-view-container').length ? 0 : 1
        },
        success: function(data) {
            // If we're in tiled editor (has map-view-container), reload only the map view
            if($('#map-view-container').length) {
                refreshBoard();
            } else {
                // For main game view, reload the entire page
                document.location.reload();
            }
        }
    });
}
