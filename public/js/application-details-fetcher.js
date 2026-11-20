// Function to fetch application details for betterment bill form
function fetchApplicationDetails(fileId, fileType) {
    if (!fileId || !fileType) {
        return;
    }
    
    fetch(`${window.location.origin}/gisedms/application-details/${fileId}/${fileType}`)
        .then(response => response.json())
        .then(data => {
            if (data.success && data.application) {
                // ST betterment is charged on the ST JSI's Recommended Site Measurement
                // (user, 2026-11-20); without it the bill is blocked until the JSI is completed.
                var landSize = parseFloat(data.recommended_site_area);
                var hasArea = landSize > 0;
                var unitsCount = parseInt(data.application.NoOfUnits) || 1;
                
                // Update the form fields if they exist
                if ($('#betterment-land-size').length) {
                    $('#betterment-land-size').val(hasArea ? landSize.toLocaleString('en-US', { maximumFractionDigits: 2 }) : '');
                }
                if ($('#betterment-units-count').length) {
                    $('#betterment-units-count').val(unitsCount);
                }
                if ($('#betterment-area-per-unit').length) {
                    $('#betterment-area-per-unit').val(hasArea ? (landSize / unitsCount).toFixed(2) : '');
                }
                $('#betterment-area-missing').toggleClass('hidden', hasArea);
                $('#calculate-betterment-btn, #generate-betterment-btn')
                    .prop('disabled', !hasArea)
                    .toggleClass('opacity-50 cursor-not-allowed', !hasArea);
                
                console.log('Application details loaded:', {
                    landSize: landSize,
                    unitsCount: unitsCount
                });
            }
        })
        .catch(error => {
            console.error('Error fetching application details:', error);
        });
}

// Auto-call fetchApplicationDetails when loadBillsForFile is called
$(document).ready(function() {
    // Override the loadBillsForFile function to include fetchApplicationDetails
    var originalLoadBillsForFile = window.loadBillsForFile;
    
    window.loadBillsForFile = function(fileId, fileType, fileno, owner) {
        // Call the original function
        if (originalLoadBillsForFile) {
            originalLoadBillsForFile(fileId, fileType, fileno, owner);
        }
        
        // Fetch application details for betterment bill form
        setTimeout(function() {
            fetchApplicationDetails(fileId, fileType);
        }, 500);
    };
});