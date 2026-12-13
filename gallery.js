// Prevent multiple limit modals from appearing simultaneously
let limitModalOpen = false;

// Queue for upload start requests that arrive before DOMContentLoaded
let pendingUploadStart = false;

// Set global upgrade URL from localized data
// Core is now free - upgrade URLs for add-ons will be handled separately
window.HEIRLOOM_PRO_URL = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard && heirgaprDashboard.upgradeUrl) 
  ? heirgaprDashboard.upgradeUrl 
  : '#';

// ========================================
// UPGRADE MODAL HANDLER
// ========================================

/**
 * Initialize upgrade modal - intercepts upgrade link clicks
 * Loads Freemius embedded checkout in a modal overlay
 */
function initUpgradeModal() {
  // Create modal HTML if it doesn't exist
  if (!document.getElementById('heirloom-upgrade-modal')) {
    const loadingText = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.i18n && heirgaprDashboard.i18n.loadingCheckout) 
      ? heirgaprDashboard.i18n.loadingCheckout
      : 'Loading checkout...';
    const modalHTML = `
      <div id="heirloom-upgrade-modal" class="heirloom-modal">
        <div class="heirloom-modal-overlay"></div>
        <div class="heirloom-modal-content">
          <button class="heirloom-modal-close" aria-label="Close">×</button>
          <div id="heirloom-checkout-container" class="heirloom-checkout-container">
            <div class="heirloom-checkout-loading">${loadingText}</div>
          </div>
        </div>
      </div>
    `;
    document.body.insertAdjacentHTML('beforeend', modalHTML);
  }

  const modal = document.getElementById('heirloom-upgrade-modal');
  const closeBtn = modal.querySelector('.heirloom-modal-close');
  const overlay = modal.querySelector('.heirloom-modal-overlay');
  const container = document.getElementById('heirloom-checkout-container');

  // Close modal
  const closeModal = () => {
    const loadingText = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.i18n && heirgaprDashboard.i18n.loadingCheckout) 
      ? heirgaprDashboard.i18n.loadingCheckout
      : 'Loading checkout...';
    modal.classList.remove('active');
    container.innerHTML = `<div class="heirloom-checkout-loading">${loadingText}</div>`;
  };

  closeBtn.addEventListener('click', closeModal);
  overlay.addEventListener('click', closeModal);

  // Intercept all upgrade links and buttons
  document.addEventListener('click', async (e) => {
    // Check for upgrade link or button
    const upgradeLink = e.target.closest('a[href="#heirloom-upgrade-modal"]');
    const upgradeButton = e.target.closest('.heirgapr-pro-upgrade, .heirgapr-limit-upgrade');
    
    if (!upgradeLink && !upgradeButton) return;

    e.preventDefault();
    
    // Open Freemius checkout in new tab (includes sandbox parameter if needed)
    window.open(window.HEIRLOOM_PRO_URL, '_blank');
  });

}

// Intercept Freemius checkout button from SDK (opens in new tab)
document.addEventListener('click', (e) => {
  const cta = e.target.closest('.heirloom-welcome-cta-button');
  if (!cta) return;
  
  e.preventDefault();
  window.open(cta.href, '_blank');
});

// Initialize modal when DOM is ready
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initUpgradeModal);
} else {
  initUpgradeModal();
}

// --- GLOBAL AJAX FUNCTION ---
// Defined in gallery.js only - uses heirgapr which is guaranteed to be available
function ajax(action, data = {}) {
  // Only run if heirgaprDashboard is available, otherwise return a failed promise
  if (typeof heirgaprDashboard === 'undefined' || !heirgaprDashboard || !heirgaprDashboard.ajax) {
    return Promise.reject(new Error('heirgaprDashboard not available'));
  }
  
  const formData = new FormData();
  formData.append('action', action);
  
  // Include nonce for user-triggered actions
  const handler = heirgaprDashboard?.ajaxHandlers?.[action];
  if (handler?.user_triggered || heirgaprDashboard?.nonce) {
    const nonce = heirgaprDashboard?.nonce || window.heirgapr_admin_nonce || '';
    if (nonce) {
      formData.append('security', nonce);
    }
  }
  
  // Handle arrays and objects properly - especially for people/albums
  for (const [key, value] of Object.entries(data)) {
    if (value === null || value === undefined) {
      formData.append(key, '');
    } else if (Array.isArray(value)) {
      // For arrays (like people/albums), append each item separately
      // Even if empty, we need to signal PHP to process it
      if (value.length === 0) {
        // Send a marker so PHP knows to clear this field
        formData.append(`${key}[]`, '__EMPTY__');
      } else {
        value.forEach(item => {
          formData.append(`${key}[]`, item);
        });
      }
    } else if (typeof value === 'object') {
      // For non-array objects, use JSON
      formData.append(key, JSON.stringify(value));
    } else {
      formData.append(key, value);
    }
  }
  
  return fetch(heirgaprDashboard.ajax, {
    method: 'POST',
    body: formData
  })
  .then(r => {
    // Try to parse JSON, fallback to empty object if invalid
    return r.text().then(text => {
      let json = {};
      try {
        if (text) {
          json = JSON.parse(text);
        }
      } catch (e) {
        // Invalid JSON - silent fallback
      }
      return { ...json, _status: r.status };
    });
  })
  .catch(err => {
    return { success: false, _status: 0, message: 'Network error' };
  });
}

function normalizePhpArray(value, field) {
  if (Array.isArray(value)) {
    return value;
  }

  // PHP serializes filtered arrays with non-sequential keys as JSON objects.
  if (value && typeof value === 'object') {
    const keys = Object.keys(value);
    if (keys.length > 0 && keys.every(key => /^(0|[1-9]\d*)$/.test(key))) {
      return Object.values(value);
    }
  }

  throw new TypeError(`Invalid ${field}: expected an array`);
}

function getCollectionPickerAlbums(response) {
  if (!response?.success) {
    throw new Error(response?.data?.message || response?.message || 'Failed to load albums');
  }

  const albums = normalizePhpArray(response.data?.albums, 'collection albums');
  if (!albums.every(album => album && Number.isSafeInteger(album.id) && album.id > 0 && typeof album.name === 'string')) {
    throw new TypeError('Invalid album in collection picker response');
  }
  return albums;
}

// --- USER CAPABILITY CHECK HELPER ---
function userHasCapability(capability) {
  if (typeof heirgaprDashboard === 'undefined' || !heirgaprDashboard || !heirgaprDashboard.userCapabilities) {
    return false;
  }
  return heirgaprDashboard.userCapabilities[capability] === '1';
}

// --- SHARING ENABLED CHECK HELPER ---
function isSharingEnabled() {
  // Both capability AND global pause status must allow sharing
  return userHasCapability('can_share') && !heirgaprDashboard?.sharesPaused;
}

// --- REQUEST ACCESS MODAL FUNCTIONS ---
/**
 * Open the request access modal
 */
function heirgapr_open_request_access_modal() {
  const modal = document.getElementById('heirgapr-request-access-modal');
  if (modal) {
    modal.style.display = 'flex';
    // Reset form
    document.getElementById('heirgapr-request-access-form').reset();
    // Hide any previous messages
    const messageEl = document.getElementById('heirgapr-request-access-message');
    if (messageEl) {
      messageEl.style.display = 'none';
      messageEl.textContent = '';
    }
    // Reset submit button state
    const submitBtn = document.getElementById('heirgapr-submit-access-request-btn');
    if (submitBtn) {
      submitBtn.disabled = false;
      const sendText = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.i18n && heirgaprDashboard.i18n.sendRequest) 
        ? heirgaprDashboard.i18n.sendRequest
        : 'Send Request';
      submitBtn.textContent = sendText;
    }
  }
}

/**
 * Close the request access modal
 */
function heirgapr_close_request_access_modal() {
  const modal = document.getElementById('heirgapr-request-access-modal');
  if (modal) {
    modal.style.display = 'none';
  }
}

/**
 * Submit access request via AJAX
 */
function heirgapr_submit_access_request() {
  const form = document.getElementById('heirgapr-request-access-form');
  const messageEl = document.getElementById('heirgapr-request-access-message');
  const modalBody = document.querySelector('#heirgapr-request-access-modal .modal-body');
  const submitBtn = document.getElementById('heirgapr-submit-access-request-btn');
  
  if (!form) return;
  
  // Disable button to prevent double submission
  if (submitBtn) {
    submitBtn.disabled = true;
    submitBtn.textContent = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.i18n && heirgaprDashboard.i18n.sending) 
      ? heirgaprDashboard.i18n.sending
      : 'Sending...';
  }
  
  // Reset error states
  document.querySelectorAll('.heirgapr-form-group').forEach(group => {
    group.classList.remove('has-error');
    // Remove any existing error icons
    const icon = group.querySelector('.heirgapr-error-icon');
    if (icon) icon.remove();
  });
  
  // Get form data
  const name = document.getElementById('heirgapr-req-name').value.trim();
  const email = document.getElementById('heirgapr-req-email').value.trim();
  const reason = document.getElementById('heirgapr-req-reason').value.trim();
  const relationship = document.getElementById('heirgapr-req-relationship').value.trim();
  
  // Track validation errors
  let hasErrors = false;
  const errorFields = [];
  
  // Validate
  if (!name) {
    const group = document.getElementById('heirgapr-req-name').parentElement.parentElement;
    group.classList.add('has-error');
    group.appendChild(createErrorIcon());
    errorFields.push('heirgapr-req-name');
    hasErrors = true;
  }
  if (!email) {
    const group = document.getElementById('heirgapr-req-email').parentElement.parentElement;
    group.classList.add('has-error');
    group.appendChild(createErrorIcon());
    errorFields.push('heirgapr-req-email');
    hasErrors = true;
  }
  if (!reason) {
    const group = document.getElementById('heirgapr-req-reason').parentElement.parentElement;
    group.classList.add('has-error');
    group.appendChild(createErrorIcon());
    errorFields.push('heirgapr-req-reason');
    hasErrors = true;
  }
  
  if (hasErrors) {
    if (messageEl) {
      messageEl.style.display = 'block';
      messageEl.textContent = 'Please fill in all required fields (marked with *)';
      messageEl.style.backgroundColor = '#fee';
      messageEl.style.color = '#c33';
      messageEl.style.borderLeft = '4px solid #c33';
    }
    // Scroll modal body to top so user sees message
    if (modalBody) {
      modalBody.scrollTop = 0;
    }
    // Re-enable button on validation error
    if (submitBtn) {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Send Request';
    }
    return;
  }
  
  // Submit via AJAX
  const formData = new FormData();
  formData.append('action', 'heirgapr_submit_access_request');
  formData.append('security', heirgaprDashboard?.accessRequestNonce || '');
  formData.append('name', name);
  formData.append('email', email);
  formData.append('reason', reason);
  formData.append('relationship', relationship);
  
  // SECURITY: AJAX URL must be localized via wp_localize_script() in PHP
  const ajaxUrl = heirgaprDashboard?.ajax;
  if (!ajaxUrl) {
    showToast('System error: AJAX endpoint not configured', 'error');
    return;
  }
  
  fetch(ajaxUrl, {
    method: 'POST',
    body: formData
  })
  .then(r => r.json())
  .then(result => {
    if (result.success) {
      if (messageEl) {
        messageEl.style.display = 'block';
        messageEl.textContent = 'Your request has been sent! We\'ll be in touch soon.';
        messageEl.style.backgroundColor = '#efe';
        messageEl.style.color = '#3c3';
        messageEl.style.borderLeft = '4px solid #3c3';
      }
      // Scroll to top to see success message
      if (modalBody) {
        modalBody.scrollTop = 0;
      }
      // Clear form
      form.reset();
      // Close modal after a short delay
      setTimeout(() => {
        heirgapr_close_request_access_modal();
      }, 2000);
    } else {
      if (messageEl) {
        messageEl.style.display = 'block';
        messageEl.textContent = result.data?.message || 'An error occurred while submitting your request';
        messageEl.style.backgroundColor = '#fee';
        messageEl.style.color = '#c33';
        messageEl.style.borderLeft = '4px solid #c33';
      }
      if (modalBody) {
        modalBody.scrollTop = 0;
      }
      // Re-enable button on error
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = 'Send Request';
      }
    }
  })
  .catch(err => {
    if (messageEl) {
      messageEl.style.display = 'block';
      messageEl.textContent = 'Error submitting request. Please try again.';
      messageEl.style.backgroundColor = '#fee';
      messageEl.style.color = '#c33';
      messageEl.style.borderLeft = '4px solid #c33';
    }
    // Re-enable button on error
    if (submitBtn) {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Send Request';
    }
    if (modalBody) {
      modalBody.scrollTop = 0;
    }
  });
}

// Initialize request access modal event listeners
function initializeRequestAccessModal() {
  const submitBtn = document.getElementById('heirgapr-submit-access-request-btn');
  const closeBtn = document.getElementById('heirgapr-close-request-access-btn');
  const modal = document.getElementById('heirgapr-request-access-modal');
  
  if (submitBtn) {
    submitBtn.addEventListener('click', heirgapr_submit_access_request);
  }
  
  if (closeBtn) {
    closeBtn.addEventListener('click', heirgapr_close_request_access_modal);
  }
  
  // Close modal when clicking on the backdrop (outside the modal content)
  if (modal) {
    modal.addEventListener('click', function(e) {
      // Only close if clicking on the modal itself, not its children
      if (e.target === modal) {
        heirgapr_close_request_access_modal();
      }
    });
  }
}

// Attach handlers immediately (outside DOMContentLoaded so they're always active)
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initializeRequestAccessModal);
} else {
  // DOMContentLoaded has already fired
  initializeRequestAccessModal();
}

/**
 * Create a small error icon to append to error fields
 */
function createErrorIcon() {
  const icon = document.createElement('span');
  icon.className = 'heirgapr-error-icon';
  icon.innerHTML = '!';
  icon.style.cssText = 'position: absolute; right: 8px; top: 50%; transform: translateY(-50%); font-size: 16px;';
  return icon;
}

/**
 * Load and apply standard fields visibility settings
 * Fetches visibility from backend and caches it globally
 * Apply to modal by hiding/showing field elements
 */
async function applyStandardFieldsVisibility() {
  try {
    // Skip AJAX for public shares FIRST - before checking heirgaprDashboard
    if (window.HEIRLOOM_LIMITS?.isPublicAccess) {
      return;
    }
    

    
    // Return early if heirgaprDashboard not available yet
    if (typeof heirgaprDashboard === 'undefined' || !heirgaprDashboard) {
      return;
    }
    
    // Return cached settings if already loaded
    if (window.STANDARD_FIELDS_VISIBILITY && window.STANDARD_FIELDS_CONFIG) {
      return;
    }

    // Fetch visibility settings from backend
    const response = await ajax('heirgapr_get_standard_fields_visibility', {});
    
    if (response.success && response.data) {
      window.STANDARD_FIELDS_VISIBILITY = response.data.visibility || {};
      window.STANDARD_FIELDS_CONFIG = response.data.fields || {};
      window.STANDARD_FIELDS_ORDER = response.data.order || {};
    }
  } catch (err) {

  }
}

/**
 * Reorder standard field containers in modal to match custom order
 * Maintains custom fields above and below sections
 */
function reorderStandardFields() {
  const fieldOrder = window.STANDARD_FIELDS_ORDER;
  if (!fieldOrder || typeof fieldOrder !== 'object') {
    return;
  }

  // Map field names to their parent container IDs
  const fieldMap = {
    'title': 'heirgapr-field-title',
    'caption': 'heirgapr-field-caption',
    'date': 'heirgapr-field-date',
    'uploaded_by': 'heirgapr-field-uploaded-by',
    'upload_date': 'heirgapr-field-upload-date',
    'location': 'heirgapr-field-location',
    'certainty': 'heirgapr-field-certainty',
    'albums': 'heirgapr-field-albums',
    'people': 'heirgapr-field-people'
  };

  // Get the modal meta container where fields live
  const modalMeta = document.getElementById('heirgapr-modal-meta');
  if (!modalMeta) {
    return;
  }

  // Find the insert point - before heirgapr-custom-fields-below
  const customFieldsBelowContainer = document.getElementById('heirgapr-custom-fields-below');
  const insertBeforeElement = customFieldsBelowContainer || null;

  // Create array of field info: [fieldId, orderId, element]
  const fieldsToReorder = [];
  for (const [fieldId, containerId] of Object.entries(fieldMap)) {
    const element = document.getElementById(containerId);
    if (element) {
      const orderValue = fieldOrder[fieldId] !== undefined ? fieldOrder[fieldId] : 999;
      fieldsToReorder.push({
        fieldId: fieldId,
        orderId: orderValue,
        element: element
      });
    }
  }

  // Sort by order value
  fieldsToReorder.sort((a, b) => a.orderId - b.orderId);

  // Reorder in DOM - insert each in order before the below-section
  fieldsToReorder.forEach((fieldInfo) => {
    if (insertBeforeElement) {
      // Insert before the custom-fields-below container
      modalMeta.insertBefore(fieldInfo.element, insertBeforeElement);
    } else {
      // Fallback: just append if below container doesn't exist
      modalMeta.appendChild(fieldInfo.element);
    }
  });
}

/**
 * Apply visibility rules to modal metadata display
 * Hides/shows field elements based on visibility settings
 */
function hideHiddenStandardFields() {
  const visibility = window.STANDARD_FIELDS_VISIBILITY;
  if (!visibility) {
    return;
  }

  const fieldMap = {
    'title': 'heirgapr-field-title',
    'caption': 'heirgapr-field-caption',
    'date': 'heirgapr-field-date',
    'location': 'heirgapr-field-location',
    'certainty': 'heirgapr-field-certainty',
    'albums': 'heirgapr-field-albums',
    'people': 'heirgapr-field-people'
  };
  Object.entries(fieldMap).forEach(([fieldName, containerId]) => {
    const isVisible = visibility[fieldName] !== false; // Default to visible if not set
    const container = document.getElementById(containerId);
    
    if (container) {
      if (isVisible) {
        container.style.display = '';
        container.classList.remove('heirgapr-hidden');
      } else {
        container.style.display = 'none';
        container.classList.add('heirgapr-hidden');
      }
    }
  });
}

// --- INITIALIZE HEIRLOOM LIMITS FROM SERVER DATA ---
// Set up global limits object from localized PHP data on page load
// Merge with any existing HEIRLOOM_LIMITS set by shortcode (preserves isPublicAccess)
if (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard && heirgaprDashboard.limits) {
  const existingLimits = window.HEIRLOOM_LIMITS || {};
  // PRESERVE existing limits (especially shareTargetId, shareType from PHP)
  // and merge with heirgaprDashboard limits without overwriting the share data
  window.HEIRLOOM_LIMITS = Object.assign({}, existingLimits, heirgaprDashboard.limits);
}

// --- REFRESH HEIRLOOM LIMITS FROM SERVER ---
// Fetches fresh limits including engagement settings (likes/comments)
// This ensures frontend respects latest dashboard settings
async function refreshHeirloomLimits() {
  try {
    // SECURITY: AJAX URL must be localized via wp_localize_script() in PHP
    const ajaxUrl = heirgaprDashboard?.ajaxUrl;
    if (!ajaxUrl) {
      HEIRGAPR_Logger?.log?.('[refreshHeirloomLimits] AJAX URL not configured');
      return;
    }
    
    const response = await fetch(`${ajaxUrl}?action=heirgapr_get_limits`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
        'X-Requested-With': 'XMLHttpRequest'
      },
      credentials: 'same-origin',
      body: `security=${encodeURIComponent(heirgaprDashboard?.nonce || '')}`
    });
    
    if (response.ok) {
      const data = await response.json();
      if (data.success && data.data) {
        // Update only engagement settings, preserve other defaults
        window.HEIRLOOM_LIMITS.enableLikes = data.data.enableLikes ?? true;
        window.HEIRLOOM_LIMITS.enableComments = data.data.enableComments ?? true;
      }
    }
  } catch (err) {
    // Silently fail - use default limits
  }
}

// --- STANDARD FIELDS VISIBILITY CACHE ---
// Store visibility settings and field order to avoid repeated AJAX calls
window.STANDARD_FIELDS_VISIBILITY = null;
window.STANDARD_FIELDS_CONFIG = null;
window.STANDARD_FIELDS_ORDER = null;

// --- HIDE BULK ACTIONS UI FOR FREE TIER OR MISSING CAPABILITIES ---
// Add class to body if user lacks Pro + both capabilities
document.addEventListener('DOMContentLoaded', () => {

  // Trigger hook for add-ons to initialize (e.g., custom fields add-on)
  if (window.heirgapr && window.heirgapr.hooks) {
    window.heirgapr.hooks.doAction('heirgapr_page_loaded');
  }

  // === SINGLE IMAGE SHARE HANDLING (runs regardless of heirgaprDashboard) ===
  const limits = window.HEIRLOOM_LIMITS || {};
  const isPublicAccess = limits.isPublicAccess === true;
  const shareType = limits.shareType || null;
  const isSingleImageShare = isPublicAccess && shareType === 'image';
  
  // SINGLE IMAGE SHARE: Hide noise and prepare for modal
  if (isSingleImageShare) {
    
    // Hide toolbar title "Refine Results"
    const toolbarTitle = document.querySelector('.heirgapr-toolbar-title');
    if (toolbarTitle) {
      toolbarTitle.style.display = 'none';
    }
    
    // Hide filter breadcrumbs
    const breadcrumbs = document.getElementById('heirgapr-filter-breadcrumbs');
    if (breadcrumbs) {
      breadcrumbs.style.display = 'none';
    }
    
    // Hide results section (counter, sort, size controls)
    const results = document.querySelector('.heirgapr-results');
    if (results) {
      results.style.display = 'none';
    }
    
    // Hide pager (load more button)
    const pager = document.querySelector('.heirgapr-pager');
    if (pager) {
      pager.style.display = 'none';
    }
    
    // Single image is displayed in grid with clean UI - no modal overlay needed
    window.isSingleImageShareMode = true;
  }

  // Only run dashboard-specific code if heirgaprDashboard is available
  if (typeof heirgaprDashboard === 'undefined' || !heirgaprDashboard) {
    return;
  }
  
  const isPro = true; // Bulk actions available for all users with proper capabilities
  const hasEditMetadata = userHasCapability('can_edit_photo_metadata');
  const hasDeletePhotos = userHasCapability('can_delete_photos');
  

  
  // If missing required capabilities, hide bulk action UI
  if (!hasEditMetadata || !hasDeletePhotos) {
    document.body.classList.add('heirgapr-no-bulk-actions');
  }
  
  // Public access mode: hide toolbar and bulk actions
  if (isPublicAccess) {
    // Hide entire toolbar (filters, search, etc.)
    const toolbar = document.querySelector('.heirgapr-toolbar');
    if (toolbar) {
      toolbar.style.display = 'none';
    }
    
    // Hide trash bar (not applicable for public access or non-logged-in users)
    const trashBar = document.getElementById('heirgapr-trash-bar');
    const isLoggedIn = heirgaprDashboard?.currentUserId;
    if (trashBar) {
      trashBar.style.display = 'none';
    }

    // Hide image counter in public access mode
    const counter = document.getElementById('heirgapr-image-counter');
    if (counter) {
      counter.style.display = 'none';
    }
  }

  // ============================================
  // SIMPLE GEAR BUTTON CLICK HANDLER (Independent)
  // ============================================
  // Attach this early, don't wait for complex initialization
  document.addEventListener('click', (e) => {
    if (e.target.classList.contains('heirgapr-user-capabilities-btn') || e.target.closest('.heirgapr-user-capabilities-btn')) {
      const btn = e.target.closest('.heirgapr-user-capabilities-btn') || e.target;
      const userId = btn.dataset.userId;
      if (userId) {

        openUserCapabilitiesModal(userId);
      }
    }
  });
});

// --- AJAX ERROR HANDLER ---
function handleAjaxError(response) {
  // Check for auth/login errors by status code
  if (response._status === 401) {
    showAuthModal('Your login session has expired. Please log in again.');
    return true;
  }
  
  // Check for permission errors
  if (response._status === 403) {
    showCapabilityModal('You don\'t have permission to perform this action.');
    return true;
  }
  
  // Check for 400 with no error message - almost certainly nonce verification failure (expired session)
  // WordPress returns empty response body for nonce errors
  if (response._status === 400 && !response.data?.message) {
    showAuthModal('Your login session has expired. Please log in again.');
    return true;
  }
  
  // Check for generic server/client errors
  if (response._status >= 400) {
    const message = response.data?.message || 'Something went wrong. Please try again.';
    showErrorModal(message);
    return true;
  }
  
  return false; // Not an error, continue processing
}

// Expose error handler globally immediately (not inside DOMContentLoaded)
window.handleAjaxError = handleAjaxError;

// ============================================
// OPEN USER CAPABILITIES MODAL (Global)
// ============================================
// This needs to be global because the click handler is attached in the first DOMContentLoaded
function openUserCapabilitiesModal(userId) {
  // Fetch current capabilities
  ajax('heirgapr_get_user_capabilities', { user_id: userId }).then(res => {
    // Check for auth/permission errors first
    if (handleAjaxError(res)) {
      return;
    }
    
    if (!res.success) {
      showToast('Failed to load capabilities: ' + (res.data?.message || 'Unknown error'), 'error');
      return;
    }

    const user = res.data.user;
    const capabilities = res.data.capabilities;
    const customizableCapabilities = res.data.customizable_capabilities || [];
    const capabilityLabels = res.data.capability_display_names || {};

    // Debug: log the user object
    
    // Build form checkboxes dynamically from customizableCapabilities (excludes non-customizable like can_view_gallery)
    let formHTML = '<div style="margin-bottom: 8px; font-size: 0.9em; color: #374151;"><strong>User can:</strong></div><form id="heirgapr-capabilities-form">';
    customizableCapabilities.forEach(cap => {
      let label = capabilityLabels[cap] || cap.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
      // Remove "Can " prefix if present
      if (label.startsWith('Can ')) {
        label = label.substring(4);
      }
      
      // Add asterisk for engagement add-on capabilities
      const isAddonCapability = cap === 'can_like' || cap === 'can_comment';
      if (isAddonCapability) {
        label += ' *';
      }
      
      const checked = capabilities[cap] === '1' ? 'checked' : '';
      formHTML += `
        <div class="heirgapr-capability-checkbox">
          <label>
            <input type="checkbox" name="${cap}" ${checked}>
            <span>${label}</span>
          </label>
        </div>
      `;
    });

    // Add view-only checkbox
    formHTML += `
      <div class="heirgapr-capability-checkbox heirgapr-capability-checkbox-full-width">
        <label>
          <input type="checkbox" name="view_only" id="heirgapr-view-only-checkbox" ${capabilities.view_only ? 'checked' : ''}>
          <span style="font-weight: bold; color: #e74c3c;">View-only mode (disables all edits)</span>
        </label>
      </div>
    </form>
    
    <!-- Footnote for add-on capabilities -->
    <div style="margin-top: 16px; font-size: 12px; color: #44;">
      <p style="margin: 0;"><span style="font-weight: 500;">*</span> requires Engagement Add-on</p>
    </div>`;

    // Build modal HTML
    const modalHTML = `
      <div class="heirloom-ui modal-wrapper" id="heirgapr-capabilities-modal" data-role-defaults='${JSON.stringify(res.data.roleDefaults)}' data-current-capabilities='${JSON.stringify(capabilities)}'>
        <div class="modal-dialog">
          <div class="modal-content">
            <div class="modal-header">
              <span>Custom Capabilities</span>
              <button type="button" class="btn-close" data-heirloom-dismiss="modal" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
              <div class="heirgapr-capabilities-user-info">
                <div class="heirgapr-capabilities-info-item">
                  User: <span class="heirgapr-capabilities-info-value">${(() => {
                    if (user.first_name && user.last_name) return `${user.first_name} ${user.last_name}`;
                    if (user.first_name) return user.first_name;
                    if (user.last_name) return user.last_name;
                    return user.email;
                  })()}</span>
                </div>
                <div class="heirgapr-capabilities-info-item">Current Role: <span class="heirgapr-capabilities-info-value role">${heirgaprDashboard.roleDisplayNames[user.role] || user.role}</span></div>
              </div>
              ${formHTML}
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-secondary" id="heirgapr-capabilities-reset" data-user-id="${user.id}">Reset to Role Defaults</button>
              <button type="button" class="btn btn-secondary" data-heirloom-dismiss="modal">Cancel</button>
              <button type="button" class="btn btn-primary" id="heirgapr-capabilities-save" data-user-id="${user.id}">Save Changes</button>
            </div>
          </div>
        </div>
      </div>
    `;

    // Remove existing modal if any
    const existingModal = document.getElementById('heirgapr-capabilities-modal');
    if (existingModal) {
      existingModal.closest('.heirloom-ui')?.remove();
    }

    // Insert new modal
    document.body.insertAdjacentHTML('beforeend', modalHTML);

    // Open modal using HeirloomUI
    const modal = document.getElementById('heirgapr-capabilities-modal');
    if (window.HeirloomUI && window.HeirloomUI.openModal) {
      window.HeirloomUI.openModal(modal);
    }

    // Manual close handlers for dynamically created modal
    const closeBtn = modal.querySelector('.btn-close');
    const cancelBtn = modal.querySelector('.modal-footer [data-heirloom-dismiss="modal"]');
    
    const closeModal = () => {
      modal.remove();
      document.body.style.overflow = '';
    };
    
    if (closeBtn) {
      closeBtn.addEventListener('click', closeModal);
    }
    if (cancelBtn) {
      cancelBtn.addEventListener('click', closeModal);
    }
    
    // Close on backdrop click
    modal.addEventListener('click', (e) => {
      if (e.target === modal) closeModal();
    });

    // Attach save handler
    const saveBtn = document.getElementById('heirgapr-capabilities-save');
    if (saveBtn) {
      saveBtn.addEventListener('click', () => {
        saveUserCapabilities(user.id, modal);
      });
    }

    // Attach reset handler
    const resetBtn = document.getElementById('heirgapr-capabilities-reset');
    if (resetBtn) {
      resetBtn.addEventListener('click', () => {
        resetUserCapabilities(user.id, modal);
      });
    }

    // View-only checkbox handler: mutually exclusive with other customizable capabilities
    // Note: can_view_gallery is always enabled (non-customizable), so view-only mode just disables editing capabilities
    const form = modal.querySelector('form#heirgapr-capabilities-form');
    const viewOnlyCheckbox = form ? form.querySelector('#heirgapr-view-only-checkbox') : null;
    
    if (form) {
      // Get all capability checkboxes (both view-only and regular)
      const allCheckboxes = form.querySelectorAll('input[type="checkbox"]');
      
      // When view-only is toggled
      if (viewOnlyCheckbox) {
        viewOnlyCheckbox.addEventListener('change', (e) => {
          if (e.target.checked) {
            // View-only is now checked: uncheck all others
            allCheckboxes.forEach(cb => {
              if (cb.id !== 'heirgapr-view-only-checkbox') {
                cb.checked = false;
              }
            });
          }
        });
      }
      
      // When any other checkbox is toggled
      allCheckboxes.forEach(checkbox => {
        if (checkbox.id !== 'heirgapr-view-only-checkbox') {
          checkbox.addEventListener('change', (e) => {
            if (e.target.checked && viewOnlyCheckbox.checked) {
              // Another checkbox is now checked and view-only is checked: uncheck view-only
              viewOnlyCheckbox.checked = false;
            }
          });
        }
      });
    }
  });
}

// ============================================
// SAVE USER CAPABILITIES (Global)
// ============================================
function saveUserCapabilities(userId, modal) {
  const form = document.getElementById('heirgapr-capabilities-form');
  if (!form) return;

  const formData = {
    user_id: userId,
  };

  // Collect checked capabilities (exclude view_only - it's UI-only)
  form.querySelectorAll('input[type="checkbox"]').forEach(checkbox => {
    if (checkbox.name !== 'view_only' && checkbox.checked) {
      formData[checkbox.name] = '1';
    }
  });

  ajax('heirgapr_set_user_capabilities', formData).then(res => {
    // Check for auth/permission errors first
    if (handleAjaxError(res)) {
      return;
    }
    
    if (res.success) {
      showToast(res.data.message, 'success');
      
      // Call the AJAX handler to get the source-of-truth on custom capabilities
      ajax('heirgapr_check_user_custom_capabilities', { user_id: userId }).then(checkRes => {
        if (checkRes.success) {
          const customIndicator = document.querySelector(`.user-role-custom-indicator[data-user-id="${userId}"]`);
          if (customIndicator) {
            if (checkRes.data.has_custom) {
              customIndicator.classList.remove('heirgapr-invisible');
            } else {
              customIndicator.classList.add('heirgapr-invisible');
            }
          }
        }
        
        // Remove modal and restore scroll
        modal.remove();
        document.body.style.overflow = '';
      });
    } else {
      showToast('Error: ' + (res.data?.message || 'Failed to save'), 'error');
    }
  });
}

// ============================================
// SHOW CONFIRM DIALOG (Global)
// ============================================
function showConfirmDialog(title, message, onConfirm, confirmButtonText = 'Confirm', cancelButtonText = 'Cancel', isDanger = false) {
  const existingModal = document.getElementById('heirgapr-confirm-modal-wrapper');
  if (existingModal) {
    existingModal.remove();
  }

  const buttonClass = isDanger ? 'btn btn-danger' : 'btn btn-primary';
  const modalHtml = `
    <div id="heirgapr-confirm-modal-wrapper" class="heirloom-ui modal-wrapper">
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">${title}</h5>
            <button type="button" class="modal-close" aria-label="Close">&times;</button>
          </div>
          <div class="modal-body">
            ${message}
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" id="heirgapr-confirm-cancel">${cancelButtonText}</button>
            <button type="button" class="${buttonClass}" id="heirgapr-confirm-ok">${confirmButtonText}</button>
          </div>
        </div>
      </div>
    </div>
  `;

  document.body.insertAdjacentHTML('beforeend', modalHtml);
  const wrapper = document.getElementById('heirgapr-confirm-modal-wrapper');

  const closeModal = () => {
    wrapper.remove();
  };

  // Close button
  wrapper.querySelector('.modal-close').addEventListener('click', closeModal);

  // Cancel button
  document.getElementById('heirgapr-confirm-cancel').addEventListener('click', closeModal);

  // Confirm button
  document.getElementById('heirgapr-confirm-ok').addEventListener('click', () => {
    closeModal();
    if (onConfirm) onConfirm();
  });

  // Backdrop click
  wrapper.addEventListener('click', (e) => {
    if (e.target === wrapper) closeModal();
  });
}

// ============================================
// RESET USER CAPABILITIES (Global)
// ============================================
function resetUserCapabilities(userId, modal) {
  try {
    // Get role defaults and current capabilities from modal data attributes
    const roleDefaults = JSON.parse(modal.getAttribute('data-role-defaults') || '{}');
    const currentCapabilities = JSON.parse(modal.getAttribute('data-current-capabilities') || '{}');
    
    // Separate adding and removing capabilities
    let addingCaps = [];
    let removingCaps = [];
    let changesCount = 0;
    
    // Show all customizable capabilities
    const customizableCaps = heirgaprDashboard.customizableCapabilities || [];
    customizableCaps.forEach(cap => {
      const current = currentCapabilities[cap];
      const willBe = roleDefaults[cap];
      
      if (current !== willBe) {
        changesCount++;
        const capLabel = heirgaprDashboard.capabilityDisplayNames[cap] || cap;
        // Remove "Can " prefix from label for cleaner output
        let cleanLabel = capLabel;
        if (cleanLabel.startsWith('Can ')) {
          cleanLabel = cleanLabel.substring(4);
        }
        
        const isAdding = current === '0' && willBe === '1';
        if (isAdding) {
          addingCaps.push(cleanLabel);
        } else {
          removingCaps.push(cleanLabel);
        }
      }
    });
    
    // Build two-column layout
    let changesHTML = '<div class="heirgapr-capability-changes-list">';
    
    // Left column: adding capabilities
    changesHTML += '<div class="heirgapr-capability-changes-column">';
    if (addingCaps.length > 0) {
      changesHTML += '<div class="heirgapr-capability-changes-column-label adding">✓ Adding</div>';
      addingCaps.forEach(cap => {
        changesHTML += `
          <div class="heirgapr-capability-change-item">
            <span class="heirgapr-capability-change-icon adding">✓</span>
            <span>${cap}</span>
          </div>
        `;
      });
    }
    changesHTML += '</div>';
    
    // Right column: removing capabilities
    changesHTML += '<div class="heirgapr-capability-changes-column">';
    if (removingCaps.length > 0) {
      changesHTML += '<div class="heirgapr-capability-changes-column-label removing">✕ Removing</div>';
      removingCaps.forEach(cap => {
        changesHTML += `
          <div class="heirgapr-capability-change-item">
            <span class="heirgapr-capability-change-icon removing">✕</span>
            <span>${cap}</span>
          </div>
        `;
      });
    }
    changesHTML += '</div>';
    changesHTML += '</div>';
    
    let fullMessage = `Reset this user to ${modal.querySelector('.heirgapr-capabilities-info-value.role')?.textContent || 'role'} defaults?`;
    if (changesCount > 0) {
      fullMessage += `<span class="heirgapr-capability-changes-header">${changesCount} change(s):</span>${changesHTML}`;
    } else {
      fullMessage += `<div style="margin-top: 12px;"><em style="font-size: 0.85em; color: #666;">User already at role defaults.</em></div>`;
    }
    
    showConfirmDialog(
      'Reset Capabilities',
      fullMessage,
      () => {
        // Proceed with reset API call
        ajax('heirgapr_reset_user_capabilities', { user_id: userId }).then(res => {
          // Check for auth/permission errors first
          if (handleAjaxError(res)) {
            return;
          }
          
          if (res.success) {
            showToast(res.data.message, 'success');
            
            // Call the AJAX handler to get the source-of-truth on custom capabilities
            ajax('heirgapr_check_user_custom_capabilities', { user_id: userId }).then(checkRes => {
              if (checkRes.success) {
                const customIndicator = document.querySelector(`.user-role-custom-indicator[data-user-id="${userId}"]`);
                if (customIndicator) {
                  if (checkRes.data.has_custom) {
                    customIndicator.classList.remove('heirgapr-invisible');
                  } else {
                    customIndicator.classList.add('heirgapr-invisible');
                  }
                }
              }
              
              // Remove modal and restore scroll
              modal.remove();
              document.body.style.overflow = '';
            });
          } else {
            showToast('Error: ' + (res.data?.message || 'Failed to reset'), 'error');
          }
        });
      },
      'Reset',
      'Cancel',
      true  // isDanger = true for red button
    );
  } catch (e) {
    showToast('Error: ' + e.message, 'error');
  }
}

// ============================================
// OPEN USER RESTRICTIONS MODAL
// ============================================
function openUserRestrictionsModal(userId) {
  // Fetch current restrictions and available collections
  ajax('heirgapr_get_user_restrictions', { user_id: userId }).then(res => {
    // Check for auth/permission errors first
    if (handleAjaxError(res)) {
      return;
    }
    
    if (!res.success) {
      showToast('Failed to load restrictions: ' + (res.data?.message || 'Unknown error'), 'error');
      return;
    }

    const user = res.data.user;
    const collections = res.data.collections || [];
    const willDisableCaps = res.data.will_disable_caps || [];
    const hasCollections = collections.length > 0;

    // Build collections HTML
    let collectionsHTML = '';
    
    if (collections.length === 0) {
      collectionsHTML += '<p style="color: #6b7280; font-style: italic;">No collections available</p>';
    } else {
      collections.forEach(collection => {
        const isChecked = collection.is_restricted ? 'checked' : '';
        collectionsHTML += `
          <div class="heirgapr-restriction-checkbox">
            <label>
              <input type="checkbox" name="collection_${collection.id}" ${isChecked}>
              <span>${escapeHtml(collection.name)}</span>
            </label>
          </div>
        `;
      });
    }

    // Build warning if capabilities will be disabled
    let warningHTML = '';
    if (willDisableCaps.length > 0) {
      warningHTML = `
        <div class="heirgapr-capabilities-warning">
          <strong>⚠️ Capabilities will be disabled:</strong><br>
          <span>
            When you apply restrictions to this user, the following capabilities will be automatically disabled:
            <br><strong>${willDisableCaps.join(', ')}</strong>
          </span>
        </div>
      `;
    }

    // Build modal HTML
    const userDisplayName = (() => {
      if (user.first_name && user.last_name) return `${user.first_name} ${user.last_name}`;
      if (user.first_name) return user.first_name;
      if (user.last_name) return user.last_name;
      return user.email;
    })();

    // Determine current access mode
    let currentMode = 'unrestricted'; // default
    if (res.data.current_restrictions && res.data.current_restrictions.length > 0) {
      currentMode = 'collections';
    } else if (res.data.user.is_blocked) {
      currentMode = 'block';
    }

    const modalHTML = `
      <div class="heirloom-ui modal-wrapper" id="heirgapr-restrictions-modal">
        <div class="modal-dialog" style="max-width: 550px;">
          <div class="modal-content">
            <div class="modal-header" style="font-size: 15px;">
              <span>User Access — ${escapeHtml(userDisplayName)}</span>
              <button type="button" class="btn-close" data-heirloom-dismiss="modal" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body heirgapr-access-modal-body">
              <div class="heirgapr-access-mode-options">
                <label class="heirgapr-access-mode-label" ${!hasCollections ? 'title="No collections have been created yet"' : ''}>
                  <input type="radio" name="access-mode" value="collections" ${currentMode === 'collections' ? 'checked' : ''} class="heirgapr-access-mode-radio" ${!hasCollections ? 'disabled' : ''}>
                  <span class="heirgapr-access-mode-label-text">Restrict to Specific Collections</span>
                  <span class="heirgapr-access-mode-info">
                    <span class="heirgapr-info-icon" title="User can only access selected collections">?</span>
                  </span>
                </label>
                <label class="heirgapr-access-mode-label">
                  <input type="radio" name="access-mode" value="block" ${currentMode === 'block' ? 'checked' : ''} class="heirgapr-access-mode-radio">
                  <span class="heirgapr-access-mode-label-text">Block User</span>
                  <span class="heirgapr-access-mode-info">
                    <span class="heirgapr-info-icon" title="User cannot access gallery at all">?</span>
                  </span>
                </label>
                <label class="heirgapr-access-mode-label">
                  <input type="radio" name="access-mode" value="unrestricted" ${currentMode === 'unrestricted' ? 'checked' : ''} class="heirgapr-access-mode-radio">
                  <span class="heirgapr-access-mode-label-text">Remove All Restrictions</span>
                  <span class="heirgapr-access-mode-info">
                    <span class="heirgapr-info-icon" title="User can access all collections">?</span>
                  </span>
                </label>
              </div>

              ${warningHTML}

              <div id="heirgapr-collections-section" class="heirgapr-collections-section">
                <label class="heirgapr-collections-label">Select at Least One Collection Below:</label>
                <div class="heirgapr-restrictions-collections">
                  ${collectionsHTML}
                </div>
              </div>

              <div id="heirgapr-block-section" class="heirgapr-access-block-section">
                <div class="heirgapr-block-info">
                  <strong>⚠️ Block User</strong>
                  <p>
                    User will be prevented from accessing the gallery entirely.
                  </p>
                </div>
              </div>

              <div id="heirgapr-unrestricted-section" class="heirgapr-access-unrestricted-section">
                <div class="heirgapr-unrestricted-info">
                  <strong>✓ Unrestricted Access</strong>
                  <p>
                    User can access all photos in the gallery.
                  </p>
                </div>
              </div>
            </div>
            <div class="modal-footer">
              <div class="heirgapr-modal-spacer"></div>
              <button type="button" class="btn btn-secondary" data-heirloom-dismiss="modal">Cancel</button>
              <button type="button" class="btn btn-primary" id="heirgapr-restrictions-save" data-user-id="${user.id}">Apply</button>
            </div>
          </div>
        </div>
      </div>
    `;

    // Remove existing modal if any
    const existingModal = document.getElementById('heirgapr-restrictions-modal');
    if (existingModal) {
      existingModal.closest('.heirloom-ui')?.remove();
    }

    // Insert new modal
    document.body.insertAdjacentHTML('beforeend', modalHTML);

    // Open modal using HeirloomUI
    const modal = document.getElementById('heirgapr-restrictions-modal');
    if (window.HeirloomUI && window.HeirloomUI.openModal) {
      window.HeirloomUI.openModal(modal);
    }

    // Manual close handlers
    const closeBtn = modal.querySelector('.btn-close');
    const cancelBtn = modal.querySelector('.modal-footer [data-heirloom-dismiss="modal"]');
    
    const closeModal = () => {
      modal.remove();
      document.body.style.overflow = '';
    };
    
    // Close on backdrop click
    const backdrop = modal.closest('.modal-wrapper');
    if (backdrop) {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) {
          closeModal();
        }
      });
    }
    
    if (closeBtn) {
      closeBtn.addEventListener('click', closeModal);
    }
    if (cancelBtn) {
      cancelBtn.addEventListener('click', closeModal);
    }

    // Mode switching (Collections, Block, or Unrestricted)
    const modeRadios = modal.querySelectorAll('input[name="access-mode"]');
    const collectionsSection = modal.querySelector('#heirgapr-collections-section');
    const blockSection = modal.querySelector('#heirgapr-block-section');
    const unrestrictedSection = modal.querySelector('#heirgapr-unrestricted-section');
    const applyBtn = document.getElementById('heirgapr-restrictions-save');

    modeRadios.forEach(radio => {
      radio.addEventListener('change', (e) => {
        if (e.target.value === 'collections') {
          collectionsSection.classList.add('show');
          blockSection.classList.remove('show');
          unrestrictedSection.classList.remove('show');
          applyBtn.textContent = 'Apply';
          applyBtn.disabled = false; // Will be updated by collection checkbox handler
          updateNoSelectionMessage();
        } else if (e.target.value === 'block') {
          collectionsSection.classList.remove('show');
          blockSection.classList.add('show');
          unrestrictedSection.classList.remove('show');
          applyBtn.textContent = 'Block User';
          applyBtn.disabled = false;
        } else {
          collectionsSection.classList.remove('show');
          blockSection.classList.remove('show');
          unrestrictedSection.classList.add('show');
          applyBtn.textContent = 'Remove Restrictions';
          applyBtn.disabled = false;
        }
      });
    });

    // Initialize display based on current mode
    const initialMode = modal.querySelector('input[name="access-mode"]:checked').value;
    if (initialMode === 'collections') {
      collectionsSection.classList.add('show');
      blockSection.classList.remove('show');
      unrestrictedSection.classList.remove('show');
      applyBtn.textContent = 'Apply';
    } else if (initialMode === 'block') {
      collectionsSection.classList.remove('show');
      blockSection.classList.add('show');
      unrestrictedSection.classList.remove('show');
      applyBtn.textContent = 'Block User';
    } else {
      collectionsSection.classList.remove('show');
      blockSection.classList.remove('show');
      unrestrictedSection.classList.add('show');
      applyBtn.textContent = 'Remove Restrictions';
    }

    // Handle checkbox changes to disable/enable Apply button
    const collectionsDiv = modal.querySelector('.heirgapr-restrictions-collections');
    const checkboxes = collectionsDiv.querySelectorAll('input[type="checkbox"]');
    
    const updateNoSelectionMessage = () => {
      const anyChecked = Array.from(checkboxes).some(cb => cb.checked);
      // Disable Apply button if no collections selected
      if (applyBtn && modal.querySelector('input[name="access-mode"]:checked').value === 'collections') {
        applyBtn.disabled = !anyChecked;
      }
    };
    
    checkboxes.forEach(checkbox => {
      checkbox.addEventListener('change', updateNoSelectionMessage);
    });
    updateNoSelectionMessage();

    // Save handler
    const saveBtn = document.getElementById('heirgapr-restrictions-save');
    if (saveBtn) {
      saveBtn.addEventListener('click', () => {
        const selectedMode = modal.querySelector('input[name="access-mode"]:checked').value;
        if (selectedMode === 'block') {
          blockUser(userId, closeModal);
        } else if (selectedMode === 'unrestricted') {
          saveUserRestrictions(userId, modal, closeModal, true);
        } else {
          saveUserRestrictions(userId, modal, closeModal);
        }
      });
    }
  });
}

// ============================================
// SAVE USER RESTRICTIONS
// ============================================
function saveUserRestrictions(userId, modal, closeModal, removeAll = false) {
  let collectionIds = [];

  if (!removeAll) {
    // Collect selected collection IDs
    const collectionsDiv = modal.querySelector('.heirgapr-restrictions-collections');
    const checkboxes = collectionsDiv.querySelectorAll('input[type="checkbox"]:checked');
    collectionIds = Array.from(checkboxes).map(cb => {
      // Extract ID from name: collection_123 -> 123
      return parseInt(cb.name.replace('collection_', ''));
    });

    // Validate: must select at least one collection
    if (collectionIds.length === 0) {
      showToast('Please select at least one collection to apply restrictions', 'error');
      return;
    }
  }

  // Send AJAX request
  ajax('heirgapr_set_user_restrictions', {
    user_id: userId,
    collection_ids: collectionIds
  }).then(res => {
    if (handleAjaxError(res)) {
      return;
    }

    if (res.success) {
      const message = removeAll ? 'All restrictions removed from user' : res.data.message;
      showToast(message, 'success');
      if (res.data.disabled_caps && res.data.disabled_caps.length > 0) {
        showToast('Disabled capabilities: ' + res.data.disabled_caps.join(', '), 'info');
      }
      
      // Update user row badge immediately without full reload
      updateUserRowBadge(userId, removeAll ? 'unrestricted' : 'restricted');
      
      // Close modal
      closeModal();
      
      // Reload users in background to keep in sync
      loadUsers();
    } else {
      showToast('Error: ' + (res.data?.message || 'Failed to save restrictions'), 'error');
    }
  });
}

// ============================================
// BLOCK USER
// ============================================
function blockUser(userId, closeModal) {
  // Call existing block user functionality
  ajax('heirgapr_block_user_access', {
    user_id: userId
  }).then(res => {
    if (handleAjaxError(res)) {
      return;
    }

    if (res.success) {
      showToast(res.data.message || 'User blocked successfully', 'success');
      
      // Update user row badge immediately
      updateUserRowBadge(userId, 'blocked');
      
      // Close modal
      closeModal();
      
      // Reload users in background to keep in sync
      loadUsers();
    } else {
      showToast('Error: ' + (res.data?.message || 'Failed to block user'), 'error');
    }
  });
}

// ============================================
// UPDATE USER ROW BADGE
// ============================================
function updateUserRowBadge(userId, status) {
  const userRow = document.querySelector(`tr[data-user-id="${userId}"]`);
  if (!userRow) return;
  
  const nameCell = userRow.querySelector('.heirgapr-user-col-name');
  if (!nameCell) return;
  
  // Remove existing badge if any
  const existingBadge = nameCell.querySelector('.heirgapr-user-badge');
  if (existingBadge) {
    existingBadge.remove();
  }
  
  // Add new badge if status requires one
  if (status === 'blocked') {
    const badge = document.createElement('div');
    badge.className = 'heirgapr-user-badge heirgapr-user-badge-blocked';
    badge.textContent = 'Blocked';
    nameCell.appendChild(badge);
  } else if (status === 'restricted') {
    const badge = document.createElement('div');
    badge.className = 'heirgapr-user-badge heirgapr-user-badge-restricted';
    badge.textContent = 'Restricted';
    nameCell.appendChild(badge);
  }
  // If 'unrestricted', just remove the badge (already done above)
}

// ========================================
// MODAL SYSTEM - Unified Modal Factory
// ========================================

/**
 * ModalSystem - Factory for creating and managing modals
 * Centralized modal management with support for typed modals and custom HTML
 */
const ModalSystem = {
  /**
   * Calculate the appropriate z-index for a new modal based on currently open modals
   * Start at 11000 to be above .heirloom-ui.modal-wrapper elements
   * @returns {number} The z-index value for the new modal
   */
  _getNextZIndex() {
    const openModals = document.querySelectorAll('.heirgapr-modal').length;
    return 11000 + (openModals * 2); // Increment by 2 for each level of nesting
  },

  /**
   * Create and show a modal
   * @param {Object} config - Modal configuration
   * @param {string} config.type - Modal type (alert, confirm, danger, input, warning, premium) OR 'custom' for raw HTML
   * @param {string} config.title - Modal title
   * @param {string} config.message - Modal message/body content
   * @param {string} config.html - Raw HTML for custom modals (used when type='custom')
   * @param {string} config.icon - Optional icon to override the default for this modal type
   * @param {Object} config.callbacks - {onConfirm, onCancel, onClose}
   * @param {Object} config.buttonHandlers - Custom button handlers for custom modals {selector: handler}
   * @param {string} config.confirmLabel - Custom confirm button text
   * @param {string} config.cancelLabel - Custom cancel button text
   * @param {string} config.inputValue - Pre-fill for input modals
   * @param {string} config.inputPlaceholder - Placeholder for input
   * @returns {HTMLElement} The modal element
   */
  create(config) {
    // Handle custom HTML modals
    if (config.type === 'custom') {
      return this._createCustomModal(config);
    }
    
    const typeConfig = heirgaprDashboard.modalTypes[config.type] || heirgaprDashboard.modalTypes.alert;
    const modal = document.createElement('div');
    modal.className = 'heirgapr-modal';
    modal.dataset.modalType = config.type;
    
    // Use custom icon if provided, otherwise use typeConfig icon
    const modalIcon = config.icon || typeConfig.icon;
    
    // Build body content
    let bodyContent = config.message || '';
    if (config.type === 'input') {
      bodyContent = `
        <div class="heirgapr-modal-form">
          <p style="margin: 0; color: #666; font-size: 14px;">${config.message || ''}</p>
          <input type="text" 
                 class="heirgapr-input" 
                 placeholder="${config.inputPlaceholder || ''}" 
                 value="${config.inputValue || ''}" />
        </div>
      `;
    }
    
    // Build buttons
    let buttonsHtml = '';
    const cancelLabel = config.cancelLabel || 'Cancel';
    const confirmLabel = config.confirmLabel || typeConfig.confirmLabel || 'Confirm';
    const confirmClass = config.confirmClass || typeConfig.confirmClass || 'btn-primary';
    
    const buttons = typeConfig.buttons || [];
    if (buttons.length > 0) {
      buttonsHtml = '<div class="heirgapr-modal-footer">';
      
      if (buttons.includes('close')) {
        buttonsHtml += `<button type="button" class="btn btn-outline-secondary heirgapr-modal-close">Close</button>`;
      }
      
      if (buttons.includes('cancel')) {
        buttonsHtml += `<button type="button" class="btn btn-outline-secondary heirgapr-modal-cancel">${cancelLabel}</button>`;
      }
      
      if (buttons.includes('confirm')) {
        buttonsHtml += `<button type="button" class="btn ${confirmClass} heirgapr-modal-confirm">${confirmLabel}</button>`;
      }
      
      if (buttons.includes('upgrade')) {
        buttonsHtml += `<button type="button" class="btn btn-outline-secondary heirgapr-modal-cancel">Not Now</button>`;
        buttonsHtml += `<button type="button" class="btn ${confirmClass} heirgapr-modal-upgrade">✨ ${confirmLabel}</button>`;
      }
      
      buttonsHtml += '</div>';
    }
    
    modal.innerHTML = `
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <span>${modalIcon} ${config.title}</span>
          <button type="button" class="btn-close heirgapr-modal-close" aria-label="Close">&times;</button>
        </div>
        <div class="heirgapr-modal-body">
          <div class="heirgapr-confirm-error" style="display: none; padding: 12px; margin-bottom: 12px; background-color: #fee; border: 1px solid #f99; border-radius: 4px; color: #c33; font-size: 14px;"></div>
          ${bodyContent}
        </div>
        ${buttonsHtml}
      </div>
    `;
    
    document.body.appendChild(modal);
    
    // Apply dynamic z-index to the modal container so it stacks properly
    const zIndex = this._getNextZIndex();
    modal.style.zIndex = zIndex;
    
    // Show modal
    requestAnimationFrame(() => modal.classList.add('show'));
    
    // Setup event handlers
    this._setupHandlers(modal, config, typeConfig);
    
    return modal;
  },

  /**
   * Create a custom modal with raw HTML and button handlers
   * Uses .heirgapr-modal for consistency with standard modals
   */
  _createCustomModal(config) {
    const modal = document.createElement('div');
    // Use standard modal class for consistency
    modal.className = 'heirgapr-modal';
    modal.dataset.modalType = 'custom';
    modal.innerHTML = config.html;
    
    document.body.appendChild(modal);
    
    // Show modal with proper display
    requestAnimationFrame(() => modal.classList.add('show'));
    
    const closeModal = () => {
      modal.classList.remove('show');
      // Call onClose callback before removing modal (works for all close methods)
      if (config.callbacks?.onClose) {
        config.callbacks.onClose();
      }
      setTimeout(() => modal.remove(), 200);
    };
    
    // Attach button handlers - use querySelectorAll to get ALL matching elements
    if (config.buttonHandlers) {
      Object.entries(config.buttonHandlers).forEach(([selector, handler]) => {
        const buttons = modal.querySelectorAll(selector);
        buttons.forEach(button => {
          button.addEventListener('click', (e) => {
            e.preventDefault();
            handler(closeModal, modal);
          });
        });
      });
    }
    
    // Apply dynamic z-index to the modal container so nested modals appear on top
    const zIndex = this._getNextZIndex();
    modal.style.zIndex = zIndex;
    
    // Close on backdrop click
    const backdrop = modal.querySelector('.heirgapr-modal-backdrop');
    if (backdrop) {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) {
          closeModal();
        }
      });
    }
    
    // Escape key support
    const handleEsc = (e) => {
      if (e.key === 'Escape') closeModal();
    };
    document.keydownHandler = handleEsc;
    document.addEventListener('keydown', handleEsc);
    
    return modal;
  },

  /**
   * Internal: Setup all event handlers for a modal
   */
  _setupHandlers(modal, config, typeConfig) {
    const closeModal = () => {
      modal.classList.remove('show');
      setTimeout(() => {
        modal.remove();
        if (document.keydownHandler) {
          document.removeEventListener('keydown', document.keydownHandler);
          delete document.keydownHandler;
        }
      }, 200);
    };
    
    // Helper functions for error display (passed to onConfirm callback)
    const displayError = (errorMessage) => {
      const errorDiv = modal.querySelector('.heirgapr-confirm-error');
      if (errorDiv) {
        errorDiv.textContent = errorMessage;
        errorDiv.style.display = 'block';
      }
    };
    
    const clearError = () => {
      const errorDiv = modal.querySelector('.heirgapr-confirm-error');
      if (errorDiv) {
        errorDiv.textContent = '';
        errorDiv.style.display = 'none';
      }
    };
    
    const handleConfirm = () => {
      let value = null;
      if (config.type === 'input') {
        value = modal.querySelector('.heirgapr-input')?.value || '';
      }
      
      // Clear error before attempting confirmation
      clearError();
      
      // Call onConfirm BEFORE closing - it can return false to stay open
      let shouldClose = true;
      if (config.callbacks?.onConfirm) {
        const result = config.callbacks.onConfirm(value, displayError);
        if (result === false) {
          shouldClose = false;
        }
      }
      
      if (shouldClose) {
        closeModal();
      }
    };
    
    const handleCancel = () => {
      closeModal();
      if (config.callbacks?.onCancel) config.callbacks.onCancel();
    };
    
    const handleUpgrade = () => {
      window.open(heirgaprDashboard.upgradeUrl, '_blank');
      closeModal();
    };
    
    // Button handlers
    modal.querySelector('.heirgapr-modal-close')?.addEventListener('click', handleCancel);
    modal.querySelector('.heirgapr-modal-cancel')?.addEventListener('click', handleCancel);
    modal.querySelector('.heirgapr-modal-confirm')?.addEventListener('click', handleConfirm);
    modal.querySelector('.heirgapr-modal-upgrade')?.addEventListener('click', handleUpgrade);
    
    // Backdrop close
    if (typeConfig.backdropClose) {
      const backdrop = modal.querySelector('.heirgapr-modal-backdrop');
      if (backdrop) {
        backdrop.addEventListener('click', handleCancel);
      }
    }
    
    // Escape key support
    const handleEsc = (e) => {
      if (e.key === 'Escape') handleCancel();
    };
    document.keydownHandler = handleEsc;
    document.addEventListener('keydown', handleEsc);
  }
};

/**
 * Update shares pagination UI
 */
function updateSharesPaginationUI(paginationState) {
  const paginationDiv = document.getElementById('heirgapr-shares-pagination');
  if (!paginationDiv) return;
  
  const prevBtn = document.getElementById('heirgapr-shares-prev-page');
  const nextBtn = document.getElementById('heirgapr-shares-next-page');
  const pageInfo = document.getElementById('heirgapr-shares-page-info');
  
  if (!prevBtn || !nextBtn || !pageInfo) return;
  
  // Disable/enable buttons based on current page
  prevBtn.disabled = paginationState.currentPage <= 1;
  nextBtn.disabled = paginationState.currentPage >= paginationState.totalPages;
  
  // Update page info
  pageInfo.textContent = `Page ${paginationState.currentPage} of ${paginationState.totalPages}`;
  
  // Show pagination if more than 1 page
  if (paginationState.totalPages > 1) {
    paginationDiv.classList.add('show');
  } else {
    paginationDiv.classList.remove('show');
  }
}

/**
 * Handle shares pagination clicks
 */
document.addEventListener('DOMContentLoaded', function() {
  const prevBtn = document.getElementById('heirgapr-shares-prev-page');
  const nextBtn = document.getElementById('heirgapr-shares-next-page');
  
  if (prevBtn) {
    prevBtn.addEventListener('click', function() {
      if (window.sharesPaginationState && window.sharesPaginationState.currentPage > 1) {
        window.loadSharesForDashboard(window.sharesPaginationState.currentPage - 1);
      }
    });
  }
  
  if (nextBtn) {
    nextBtn.addEventListener('click', function() {
      if (window.sharesPaginationState && window.sharesPaginationState.currentPage < window.sharesPaginationState.totalPages) {
        window.loadSharesForDashboard(window.sharesPaginationState.currentPage + 1);
      }
    });
  }
});

function showAuthModal(message) {
  ModalSystem.create({
    type: 'custom',
    html: `
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <span>🔐 Login Required</span>
          <button type="button" class="btn-close heirgapr-auth-close" aria-label="Close">&times;</button>
        </div>
        <div class="heirgapr-modal-body">
          <p>${message}</p>
        </div>
        <div class="heirgapr-modal-footer">
          <button type="button" class="btn btn-outline-secondary heirgapr-auth-cancel">Cancel</button>
          <button type="button" class="btn btn-primary heirgapr-auth-login">Login</button>
        </div>
      </div>
    `,
    buttonHandlers: {
      '.heirgapr-auth-close': (closeModal) => closeModal(),
      '.heirgapr-auth-cancel': (closeModal) => closeModal(),
      '.heirgapr-auth-login': (closeModal) => {
        window.location.href = heirgaprDashboard.loginUrl;
        closeModal();
      }
    }
  });
}

function showCapabilityModal(message) {
  ModalSystem.create({
    type: 'custom',
    html: `
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <span>🚫 Permission Denied</span>
          <button type="button" class="btn-close heirgapr-cap-close" aria-label="Close">&times;</button>
        </div>
        <div class="heirgapr-modal-body">
          <p>${message}</p>
          <p style="font-size: 0.9em; color: #666; margin-top: 12px;">If you believe you should have access to this feature, please contact an administrator.</p>
        </div>
        <div class="heirgapr-modal-footer">
          <button type="button" class="btn btn-outline-secondary heirgapr-cap-close">Close</button>
        </div>
      </div>
    `,
    buttonHandlers: {
      '.heirgapr-cap-close': (closeModal) => closeModal()
    }
  });
}

function showErrorModal(message) {
  ModalSystem.create({
    type: 'alert',
    title: 'Error',
    message: message,
    confirmLabel: 'Close'
  });
}

function showInfoModal(title, message) {
  ModalSystem.create({
    type: 'custom',
    html: `
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <span>ℹ️ ${title}</span>
          <button type="button" class="btn-close heirgapr-info-close" aria-label="Close">&times;</button>
        </div>
        <div class="heirgapr-modal-body">
          ${message}
        </div>
        <div class="heirgapr-modal-footer">
          <button type="button" class="btn btn-primary heirgapr-info-dismiss">Dismiss</button>
        </div>
      </div>
    `,
    buttonHandlers: {
      '.heirgapr-info-close': (closeModal) => closeModal(),
      '.heirgapr-info-dismiss': (closeModal) => closeModal()
    }
  });
}

/**
 * Show upgrade modal with context-aware messaging
 * Admins see upgrade link, non-admins see "contact admin" message
 * @param {string} message - The upgrade message/explanation for admins
 * @param {string} adminMessage - Optional custom message for non-admins (defaults to "Contact administrator")
 */
function showUpgradeModal(message, adminMessage = null) {
  const canUpgrade = heirgaprDashboard && heirgaprDashboard.canMakeUpgrade;
  
  if (canUpgrade) {
    showProFeatureModal(message);
  } else {
    const finalMessage = adminMessage || `${message}<br><br>Contact your site administrator to upgrade.`;
    showInfoModal('Pro Feature', finalMessage);
  }
}

function showConfirmModal(title, message, onConfirm, confirmLabel = 'Confirm', cancelLabel = 'Cancel', confirmButtonClass = 'btn-danger', customIcon = null, onCancel = null) {
  return ModalSystem.create({
    type: 'confirm',
    title: title,
    message: message,
    confirmLabel: confirmLabel,
    cancelLabel: cancelLabel,
    confirmClass: confirmButtonClass,
    icon: customIcon,
    callbacks: {
      onConfirm: (value, displayError) => {
        if (onConfirm) {
          return onConfirm(displayError);
        }
      },
      onCancel: () => {
        if (onCancel) {
          onCancel();
        }
      }
    }
  });
}

/**
 * Show upgrade modal for Pro features
 */
function showProFeatureModal(featureMessage) {
  // Prevent multiple modals from opening simultaneously
  if (typeof proFeatureModalOpen !== 'undefined' && proFeatureModalOpen) return;
  window.proFeatureModalOpen = true;
  
  const upgradeUrl = (heirgaprDashboard && heirgaprDashboard.upgradeUrl) || window.HEIRLOOM_PRO_URL || '#';
  const isAdmin = heirgaprDashboard && heirgaprDashboard.isAdmin;
  

  
  let footerButtons = '';
  if (isAdmin) {
    footerButtons = `
      <button type="button" class="btn btn-outline-secondary heirgapr-pro-not-now">Not Now</button>
      <button type="button" class="btn btn-primary heirgapr-pro-upgrade" style="background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); border: none;">✨ Upgrade to Pro</button>
    `;
  } else {
    footerButtons = `
      <button type="button" class="btn btn-primary heirgapr-pro-ok">OK</button>
    `;
  }
  
  ModalSystem.create({
    type: 'custom',
    html: `
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <span>Pro Feature</span>
          <button type="button" class="btn-close heirgapr-modal-close heirgapr-pro-not-now" aria-label="Close">&times;</button>
        </div>
        <div class="heirgapr-modal-body">
          <p style="margin: 0; font-size: 14px; color: #666; line-height: 1.6; text-align: center;">${featureMessage}</p>
        </div>
        <div class="heirgapr-modal-footer" style="display: flex; gap: 12px;">
          ${footerButtons}
        </div>
      </div>
    `,
    buttonHandlers: {
      '.heirgapr-pro-not-now': (closeModal) => {
        closeModal();
      },
      '.heirgapr-pro-upgrade': (closeModal) => {
        window.open(upgradeUrl, '_blank');
        closeModal();
      },
      '.heirgapr-pro-ok': (closeModal) => {
        closeModal();
      }
    },
    callbacks: {
      onClose: () => {
        window.proFeatureModalOpen = false;
      }
    }
  });
}

function showLimitReachedModal(resourceType, actionContext = {}) {
  // No artificial limits - this function is kept for backward compatibility but no longer shows modal
  limitModalOpen = false;
  return;

  const onBack = actionContext.onBack;
  const isAdmin = heirgaprDashboard && heirgaprDashboard.isAdmin;
  
  // Use custom message if provided, otherwise build context-specific message
  let contextMessage = actionContext.customMessage || `You've reached the ${resourceLabel} limit`;
  let actionDescription = '';
  
  if (!actionContext.customMessage && actionContext.action) {
    if (actionContext.action === 'add-albums-to-photo') {
      actionDescription = `You tried to add ${actionContext.count} new album${actionContext.count !== 1 ? 's' : ''} to this photo, but you already have ${current} albums created. This would take you over the limit of ${max} albums.`;
    } else if (actionContext.action === 'add-people-to-photo') {
      actionDescription = `You tried to tag ${actionContext.count} new ${actionContext.count === 1 ? 'person' : 'people'} on this photo, but you've already tagged ${current} people. This would take you over the limit of ${max} people.`;
    } else if (actionContext.action === 'create-album') {
      actionDescription = `You tried to create a new album, but you've already created ${current} albums.`;
    } else if (actionContext.action === 'create-person') {
      actionDescription = `You tried to tag a new person, but you've already tagged ${current} people.`;
    }
  }
  
  // Role-aware messaging
  const upgradeMsg = isAdmin 
    ? `Upgrade to Pro for unlimited albums, share albums with anyone, bulk operations, and likes & comments.`
    : `Your site admin can upgrade to Pro for unlimited albums, share albums with anyone, bulk operations, and likes & comments.`;
  
  // Build footer buttons based on admin status
  let footerButtons = '';
  if (onBack) {
    // When back callback is provided, show back and upgrade buttons
    if (isAdmin) {
      footerButtons = `
        <button type="button" class="btn btn-secondary heirgapr-limit-back">Back to Edit</button>
        <button type="button" class="btn btn-primary heirgapr-limit-upgrade">✨ Upgrade to Pro</button>
      `;
    } else {
      // Non-admin: just back button
      footerButtons = `
        <button type="button" class="btn btn-secondary heirgapr-limit-back">Back to Edit</button>
      `;
    }
  } else {
    // Default: show not now and upgrade buttons
    if (isAdmin) {
      footerButtons = `
        <button type="button" class="btn btn-secondary heirgapr-limit-not-now">Not Now</button>
        <button type="button" class="btn btn-primary heirgapr-limit-upgrade">✨ Upgrade to Pro</button>
      `;
    } else {
      // Non-admin: just close button
      footerButtons = `
        <button type="button" class="btn btn-primary heirgapr-limit-ok">OK</button>
      `;
    }
  }
  
  ModalSystem.create({
    type: 'custom',
    html: `
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <span>🚫 Limit Reached</span>
          <button type="button" class="btn-close heirgapr-limit-close" aria-label="Close">&times;</button>
        </div>
        <div class="heirgapr-modal-body" style="text-align: center;">
          <p style="font-size: 18px; font-weight: 600; margin: 0 0 12px 0;">${contextMessage}</p>
          ${actionDescription ? `<p style="color: #666; margin: 0 0 16px 0; font-size: 14px; line-height: 1.6;">${actionDescription}</p>` : ''}
          ${!actionContext.customMessage ? `<p style="font-size: 18px; font-weight: bold; color: #667eea; margin: 0 0 20px 0;">${resourceType === 'albums' ? 'Album Limit' : 'People Limit'}: ${max}</p>` : ''}
          <p style="color: #666; margin: 0 0 16px 0; line-height: 1.6;">${upgradeMsg}</p>
        </div>
        <div class="heirgapr-modal-footer">
          ${footerButtons}
        </div>
      </div>
    `,
    buttonHandlers: {
      '.heirgapr-limit-close': (closeModal) => {
        limitModalOpen = false;
        closeModal();
      },
      '.heirgapr-limit-not-now': (closeModal) => {
        limitModalOpen = false;
        closeModal();
      },
      '.heirgapr-limit-ok': (closeModal) => {
        limitModalOpen = false;
        closeModal();
      },
      '.heirgapr-limit-upgrade': (closeModal) => {

        limitModalOpen = false;
        window.open(upgradeUrl, '_blank');
        closeModal();
      },
      '.heirgapr-limit-back': (closeModal) => {
        closeModal();
        if (onBack) onBack();
        limitModalOpen = false;
      }
    },
    callbacks: {
      onClose: () => {
        limitModalOpen = false;
      }
    }
  });
}

// Limit checking functions removed - all users have unlimited albums/people

// --- ALBUM/PEOPLE MANAGER MODULE-LEVEL STATE ---
let albumsPeopleManagerModal = null;
let managerType = null;
let managerImageId = null;
let managerSelectedItems = [];
let pendingNewItems = [];  // Track items added in current modal session for limit checking

// Limit checks removed - all users have unlimited albums/people

// --- CLOSE ALBUM/PEOPLE MANAGER MODAL (before createAndAttachAlbumsPeopleManagerModal references it) ---
function closeAlbumsPeopleManager() {
  if (albumsPeopleManagerModal) {
    albumsPeopleManagerModal.remove();
    albumsPeopleManagerModal = null;
  }
  managerType = null;
  managerImageId = null;
  managerSelectedItems = [];
  pendingNewItems = [];  // Reset pending items when modal closes
}

// --- CREATE ALBUM/PEOPLE MANAGER MODAL (on-demand) ---
function createAndAttachAlbumsPeopleManagerModal() {
  const modalHTML = `
    <div id="heirgapr-albums-people-manager-modal" class="heirgapr-modal">
      <div class="heirgapr-modal-backdrop"></div>
      <div class="heirgapr-modal-content">
        <div class="heirgapr-modal-header">
          <h3 id="heirgapr-manager-title">Manage Albums</h3>
          <button type="button" class="heirgapr-modal-close" id="heirgapr-manager-close">×</button>
        </div>
        
        <div class="heirgapr-modal-body">
          <!-- AVAILABLE ITEMS SECTION -->
          <div class="heirgapr-manager-section" id="heirgapr-manager-available-section">
            <label class="heirgapr-manager-section-label">Available Items</label>
            <input type="text" id="heirgapr-manager-search" placeholder="Search items..." />
            <div id="heirgapr-manager-list" class="heirgapr-manager-list">
              <p style="color: #999; text-align: center; padding: 20px;">Loading...</p>
            </div>
          </div>
          
          <!-- CREATE NEW ITEM SECTION -->
          <div class="heirgapr-manager-section" id="heirgapr-manager-create-section">
            <label class="heirgapr-manager-section-label">Add New Item</label>
            <div id="heirgapr-manager-error" class="heirgapr-manager-error" style="display: none;"></div>
            <div class="heirgapr-manager-create">
              <input type="text" id="heirgapr-manager-new-item" placeholder="e.g., Family Vacation" />
              <button type="button" class="btn btn-info" id="heirgapr-manager-create-btn">Create</button>
            </div>
          </div>
        </div>
        
        <div class="heirgapr-modal-footer">
          <button type="button" class="btn btn-secondary" id="heirgapr-manager-cancel">Cancel</button>
          <button type="button" class="btn btn-primary" id="heirgapr-manager-save">Save</button>
        </div>
      </div>
    </div>
  `;
  
  document.body.insertAdjacentHTML('beforeend', modalHTML);
  
  // Get references to elements
  const modal = document.getElementById('heirgapr-albums-people-manager-modal');
  const closeBtn = document.getElementById('heirgapr-manager-close');
  const cancelBtn = document.getElementById('heirgapr-manager-cancel');
  const searchInput = document.getElementById('heirgapr-manager-search');
  const createBtn = document.getElementById('heirgapr-manager-create-btn');
  const newItemInput = document.getElementById('heirgapr-manager-new-item');
  const saveBtn = document.getElementById('heirgapr-manager-save');
  const errorContainer = document.getElementById('heirgapr-manager-error');
  
  // Function to display errors in the modal
  function showModalError(message) {
    errorContainer.textContent = message;
    errorContainer.classList.add('show');
    errorContainer.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
  
  // Function to clear errors
  function clearModalError() {
    errorContainer.textContent = '';
    errorContainer.classList.remove('show');
  }
  
  // Clear error when user starts typing
  newItemInput.addEventListener('input', clearModalError);
  
  // Attach event listeners
  closeBtn.addEventListener('click', () => {
    clearModalError();
    closeAlbumsPeopleManager();
  });
  cancelBtn.addEventListener('click', () => {
    clearModalError();
    closeAlbumsPeopleManager();
  });
  
  // Close modal when clicking backdrop
  modal.addEventListener('click', (e) => {
    if (e.target.id === 'heirgapr-albums-people-manager-modal' || e.target.classList.contains('heirgapr-modal-backdrop')) {
      closeAlbumsPeopleManager();
    }
  });
  
  // Search/filter functionality
  searchInput.addEventListener('input', (e) => {
    const searchTerm = e.target.value.toLowerCase();
    const labels = document.querySelectorAll('#heirgapr-manager-list label');
    labels.forEach(label => {
      const itemName = label.querySelector('span').textContent.toLowerCase();
      label.style.display = itemName.includes(searchTerm) ? '' : 'none';
    });
  });
  
  // Create new item button
  createBtn.addEventListener('click', () => {
    let newItem = newItemInput.value.trim();
    
    // VALIDATION: Check if name is empty
    if (!newItem) {
      showModalError(`Please enter a name for the new ${managerType === 'albums' ? 'album' : 'person'}`);
      newItemInput.focus();
      return;
    }
    
    // Clean any residual JSON artifacts from the input
    newItem = newItem.replace(/^[\["]+/, '').replace(/[\]"']+$/, '');
    
    // VALIDATION: Check if name already exists (case-insensitive)
    const existingNames = Array.from(document.querySelectorAll('#heirgapr-manager-list label span')).map(span => span.textContent.toLowerCase());
    if (existingNames.includes(newItem.toLowerCase())) {
      showModalError(`This ${managerType === 'albums' ? 'album' : 'person'} already exists`);
      newItemInput.value = '';
      newItemInput.focus();
      return;
    }
    
    // No artificial limits - add album or person directly
    if (newItem) {
      // Add to selected items if not already there
      if (!managerSelectedItems.includes(newItem)) {
        managerSelectedItems.push(newItem);
      }
      // Add to the list as a checked item
      const label = document.createElement('label');
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.className = 'heirgapr-manager-checkbox';
      checkbox.value = newItem;
      checkbox.checked = true;
      checkbox.addEventListener('change', () => {
        if (checkbox.checked && !managerSelectedItems.includes(newItem)) {
          managerSelectedItems.push(newItem);
        } else if (!checkbox.checked) {
          managerSelectedItems = managerSelectedItems.filter(item => item !== newItem);
        }
      });
      const span = document.createElement('span');
      span.textContent = newItem;
      label.appendChild(checkbox);
      label.appendChild(span);
      document.getElementById('heirgapr-manager-list').appendChild(label);
      newItemInput.value = '';
      
      // Track this as a pending new item for limit checking
      pendingNewItems.push(newItem);
    }
  });
  
  // Allow Enter key to create item
  newItemInput.addEventListener('keypress', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      createBtn.click();
    }
  });
  
  // Save button handler
  saveBtn.addEventListener('click', async () => {
    if (!managerImageId) return;
    
    // Save via AJAX - send as array for taxonomies
    const metadata = {
      id: managerImageId,
      expected_modified: currentImagePostModified,
    };
    
    // Send as array for proper taxonomy handling
    if (managerType === 'albums') {
      metadata['albums'] = managerSelectedItems;
    } else if (managerType === 'people') {
      metadata['people'] = managerSelectedItems;
    }
    
    try {
      // Include field structure hash for stale-data detection
      const hashToSend = window.currentFieldStructureHash || null;
      if (hashToSend) {
        metadata.fieldStructureHash = hashToSend;
      }

      const res = await ajax('heirgapr_save_meta', metadata);
      
      if (res && res.success) {
    showToast(heirgaprDashboard.i18n.albumsUpdated, 'success');
        
        // Update global limits counters to reflect newly added items
        if (window.HEIRLOOM_LIMITS && pendingNewItems.length > 0) {
          if (managerType === 'albums') {
            window.HEIRLOOM_LIMITS.currentAlbums = (window.HEIRLOOM_LIMITS.currentAlbums || 0) + pendingNewItems.length;
          } else if (managerType === 'people') {
            window.HEIRLOOM_LIMITS.currentPeople = (window.HEIRLOOM_LIMITS.currentPeople || 0) + pendingNewItems.length;
          }
        }
        
        // Update the display text in main modal with selected items
        const displaySpan = document.getElementById(`heirgapr-${managerType}-text`);
        if (displaySpan) {
          displaySpan.innerHTML = managerSelectedItems.length > 0 
            ? managerSelectedItems.join(', ')
            : '<em class="heirgapr-empty-text">None</em>';
          // Ensure any corrupted text is cleaned
          cleanMetadataDisplayText();
        }
        
        // Update modified info section if returned from server
        if (res.data?.modified_date_formatted && res.data?.modified_author) {
          const modifiedLine = document.getElementById('heirgapr-info-modified-line');
          if (modifiedLine) {
            modifiedLine.textContent = `Last Updated ${res.data.modified_date_formatted} by ${res.data.modified_author}`;
          }
        }
        
        // Update form state to reflect new values
        currentImagePostModified = res.data?.post_modified || currentImagePostModified;
        closeAlbumsPeopleManager();
      } else {
        // Check for auth/permission errors first
        if (handleAjaxError(res)) {
          return;
        }
        
        // Show error message from server or generic error
        const errorMsg = res.data?.message || 'Error saving changes';
        showModalError(errorMsg);
      }
    } catch (err) {
      showModalError('Error saving changes. Please try again.');
    }
  });
  
  return modal;
}

// --- HEIRLOOM UI TOAST NOTIFICATION SYSTEM ---
function showToast(message, type = 'success', duration = null) {
  if (typeof window.HeirloomUI === 'undefined') {
    return;
  }

  // Calculate duration based on message length and type if not specified
  if (duration === null) {
    const messageLength = message.length;
    // Error and warning messages stay longer so they can be read
    if (type === 'error') {
      duration = 15000;  // Errors: 15 seconds - long enough to read and take action
    } else if (type === 'warning') {
      duration = 10000;  // Warnings: 10 seconds
    } else if (messageLength < 40) {
      duration = 4000;   // Small success/info: 4 seconds
    } else if (messageLength < 80) {
      duration = 6000;   // Medium: 6 seconds
    } else {
      duration = 10000;  // Large: 10 seconds
    }
  }

  window.HeirloomUI.showToast(message, {
    type: type,
    duration: duration
  });
}

// --- Function to check and update full dates setting ---
let fullDatesEnabled = false; // Cache the setting
let fullDatesEnabledPromise = null; // Cache the promise to avoid multiple AJAX calls
function loadAndCheckFullDatesEnabled() {
  // Skip AJAX for public shares FIRST - before checking heirgaprDashboard
  if (window.HEIRLOOM_LIMITS?.isPublicAccess) {
    fullDatesEnabled = false;
    return Promise.resolve(false);
  }
  
  // Return early if heirgaprDashboard not available
  if (typeof heirgaprDashboard === 'undefined' || !heirgaprDashboard) {
    return Promise.resolve(false);
  }
  
  // Return existing promise if already loading/loaded
  if (fullDatesEnabledPromise) return fullDatesEnabledPromise;
  
  // Create and store the promise
  fullDatesEnabledPromise = ajax('heirgapr_get_settings', {}).then(res => {
    // Check for auth/permission errors first (though unlikely for this GET call)
    if (handleAjaxError(res)) {
      return;
    }
    
    if (res.success) {
      fullDatesEnabled = res.data.enable_full_dates;
      const dateTabYear = document.getElementById('heirgapr-date-tab-year');
      const dateTabFull = document.getElementById('heirgapr-date-tab-full');
      const dateInput = document.getElementById('heirgapr-date-edit');
      const yearInput = document.getElementById('heirgapr-year-edit');
      
      if (fullDatesEnabled) {
        // Show both tabs, allow switching to full date
        if (dateTabYear) dateTabYear.style.display = 'block';
        if (dateTabFull) dateTabFull.style.display = 'block';
      } else {
        // Hide both tabs - user can only enter year anyway, no need for tab button
        if (dateTabYear) dateTabYear.style.display = 'none';
        if (dateTabFull) dateTabFull.style.display = 'none';
        // Clear any date input value
        if (dateInput && dateInput.value) {
          const parts = dateInput.value.split('-');
          if (yearInput && parts[0]) {
            yearInput.value = parts[0];
          }
          dateInput.value = '';
        }
      }
      return fullDatesEnabled; // Return the setting value from the promise
    }
  }).catch(err => {

    return false; // Default to false on error
  });
  
  return fullDatesEnabledPromise;
}

// --- GALLERY SLIDER POSITION PERSISTENCE ---
/**
 * Load saved gallery slider position from user preferences
 */
async function loadGallerySliderPosition() {
  try {
    // Skip for public shares or non-logged-in users - use default slider position
    if (window.HEIRLOOM_LIMITS?.isPublicAccess || !heirgaprDashboard?.currentUserId) {
      return;
    }

    const gridSizeSlider = document.getElementById('heirgapr-grid-size');
    if (!gridSizeSlider) return;

    const response = await ajax('heirgapr_get_gallery_slider_position', {});
    if (response.success && response.data) {
      const savedPosition = parseInt(response.data.position);
      if (savedPosition >= 100 && savedPosition <= 300) {
        gridSizeSlider.value = savedPosition;
        // Trigger input event to update UI with the loaded position
        gridSizeSlider.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }
  } catch (err) {
    // Silently fail - use default position
  }
}

/**
 * Save current gallery slider position to user preferences
 */
async function saveGallerySliderPosition() {
  try {
    // Skip if not logged in - don't save preferences for non-logged-in users
    if (!heirgaprDashboard?.currentUserId) {
      return;
    }

    const gridSizeSlider = document.getElementById('heirgapr-grid-size');
    if (!gridSizeSlider) return;

    const position = parseInt(gridSizeSlider.value);
    if (position >= 100 && position <= 300) {
      const response = await ajax('heirgapr_save_gallery_slider_position', { position });
      if (!response.success) {
        // Silently fail - position not saved
      }
    }
  } catch (err) {
    // Silently fail - position not saved
  }
}

/**
 * Load saved gallery sort order from user preferences
 */
async function loadGallerySortOrder() {
  try {
    // Skip for public shares or non-logged-in users - use default sort order
    if (window.HEIRLOOM_LIMITS?.isPublicAccess || !heirgaprDashboard?.currentUserId) {
      return;
    }

    const sortDropdown = document.getElementById('heirgapr-sort-by');
    if (!sortDropdown) {
      return;
    }


    const response = await ajax('heirgapr_get_gallery_sort_order', {});
    
    if (response.success && response.data) {
      const savedSort = response.data.sort;
      const allowedSorts = ['post_date_desc', 'post_date_asc', 'photo_date_desc', 'photo_date_asc', 'views_desc'];
      
      if (allowedSorts.includes(savedSort)) {
        sortDropdown.value = savedSort;
        currentSort = savedSort;
      }
    } else {

    }
  } catch (err) {

  }
}

/**
 * Save current gallery sort order to user preferences
 */
async function saveGallerySortOrder(sortValue) {
  try {
    // Skip if not logged in - don't save preferences for non-logged-in users
    if (!heirgaprDashboard?.currentUserId) {
      return;
    }

    const allowedSorts = ['post_date_desc', 'post_date_asc', 'photo_date_desc', 'photo_date_asc', 'views_desc'];
    if (!allowedSorts.includes(sortValue)) {
      return;
    }

    const response = await ajax('heirgapr_save_gallery_sort_order', { sort: sortValue });
    if (!response.success) {
    } else {
    }
  } catch (err) {
  }
}

// --- APPEARANCE SETTINGS ---
// Only set defaults if PHP hasn't already injected settings
if (!window.appearanceSettings) {
  window.appearanceSettings = {
    empty_field_display: 'show_dash',  // 'show_dash' or 'hide'
    show_breadcrumbs: true,
    show_gallery_filters: true,
  };
}

/**
 * Load appearance settings from backend and apply them
 */
async function loadAppearanceSettings() {
  try {
    // Settings are injected directly from PHP before this script runs
    // Just apply them immediately
    applyAppearanceSettings();
  } catch (err) {
    // Settings apply failed, use defaults
  }
}

/**
 * Apply appearance settings to gallery UI
 */
function applyAppearanceSettings() {
  // Toggle breadcrumbs visibility using CSS class
  const breadcrumbs = document.getElementById('heirgapr-filter-breadcrumbs');
  if (breadcrumbs) {
    if (window.appearanceSettings.show_breadcrumbs) {
      breadcrumbs.classList.remove('heirgapr-hidden');
    } else {
      breadcrumbs.classList.add('heirgapr-hidden');
    }
  }
  
  // Toggle gallery filters visibility using CSS class
  const filters = document.querySelector('.heirgapr-toolbar');
  if (filters) {
    if (window.appearanceSettings.show_gallery_filters) {
      filters.classList.remove('heirgapr-hidden');
    } else {
      filters.classList.add('heirgapr-hidden');
    }
  }
}

/**
 * Load and inject gallery footer
 */
async function loadAndInjectFooter() {
  try {
    const response = await ajax('heirgapr_get_footer');
    if (response.success && response.data.html) {
      // Find the pager element
      const pager = document.querySelector('.heirgapr-pager');
      if (pager && pager.parentElement) {
        // Create a temporary wrapper to parse the footer HTML
        const temp = document.createElement('div');
        temp.innerHTML = response.data.html;
        
        // Insert footer after pager
        pager.parentElement.insertBefore(temp.firstElementChild, pager.nextSibling);

        
        // Setup footer event handlers
        setupFooterHandlers();
      } else {

      }
    }
  } catch (err) {
    console.error('[Gallery.js] Error loading footer:', err);
  }
}

/**
 * Setup footer event handlers (upgrade link click handler, etc.)
 */
function setupFooterHandlers() {
  const upgradeLink = document.querySelector('.heirgapr-footer-upgrade-link');
  
  if (!upgradeLink) return;
  
  // Attach click handler for upgrade link
  upgradeLink.addEventListener('click', (e) => {
    e.preventDefault();
    const canUpgrade = heirgaprDashboard && heirgaprDashboard.canMakeUpgrade;
    
    if (canUpgrade) {
      showProFeatureModal('Upgrade to Pro for unlimited albums, share albums with anyone, bulk operations, and likes & comments.');
    } else {
      showInfoModal('Pro Feature', 'Upgrade to Pro for unlimited albums, share albums with anyone, bulk operations, and likes & comments.<br><br>Contact your site administrator to upgrade.');
    }
  });
}

/**
 * Apply field visibility settings to toolbar filters
 * Hides individual filter controls based on admin visibility settings
 */
function applyFilterFieldsVisibility() {
  try {
    // Get field visibility from appearance settings
    const fieldVis = window.appearanceSettings?.field_visibility;
    if (!fieldVis) {

      return;
    }

    // Map visibility keys to filter element IDs
    const filterMap = {
      'date': 'heirgapr-filter-year',
      'albums': 'heirgapr-filter-album',
      'people': 'heirgapr-filter-people',
      'location': 'heirgapr-filter-location',
      'caption': 'heirgapr-filter-caption'
    };

    // Apply visibility to each field
    Object.entries(filterMap).forEach(([fieldKey, elementId]) => {
      const filterEl = document.getElementById(elementId);
      if (!filterEl) return;

      const isVisible = fieldVis[fieldKey] !== false; // Default to visible if not specified
      
      if (isVisible) {
        filterEl.classList.remove('hidden');

      } else {
        filterEl.classList.add('hidden');

      }
    });

    // Check if all filters are hidden
    const toolbar = document.querySelector('.heirgapr-toolbar');
    const toolbarTitle = document.querySelector('.heirgapr-toolbar-title');
    if (toolbar) {
      const visibleFilters = toolbar.querySelectorAll('.heirgapr-filter:not(.hidden)').length;
      if (visibleFilters === 0) {

        toolbar.classList.add('all-filters-hidden');
        if (toolbarTitle) toolbarTitle.style.display = 'none';
      } else {
        toolbar.classList.remove('all-filters-hidden');
        if (toolbarTitle) toolbarTitle.style.display = '';
      }
    }

    // Map bulk action IDs to field keys
    const bulkActionMap = {
      'heirgapr-bulk-action-date': 'date',
      'heirgapr-bulk-action-albums': 'albums',
      'heirgapr-bulk-action-people': 'people',
      'heirgapr-bulk-action-location': 'location'
    };

    // Hide bulk action menu items for hidden fields
    Object.entries(bulkActionMap).forEach(([btnId, fieldKey]) => {
      const bulkActionBtn = document.getElementById(btnId);
      if (!bulkActionBtn) return;

      const isVisible = fieldVis[fieldKey] !== false;
      
      if (isVisible) {
        bulkActionBtn.classList.remove('hidden');
        bulkActionBtn.style.display = '';

      } else {
        bulkActionBtn.classList.add('hidden');
        bulkActionBtn.style.display = 'none';

      }
    });

    // Check if all bulk action items are hidden
    const bulkDropdown = document.getElementById('heirgapr-bulk-actions-dropdown');
    if (bulkDropdown) {
      const visibleBulkItems = bulkDropdown.querySelectorAll('.heirgapr-bulk-menu-item:not(.hidden)').length;
      if (visibleBulkItems === 0) {

        bulkDropdown.style.display = 'none';
      } else {
        bulkDropdown.style.display = '';
      }
    }

  } catch (err) {

  }
}

/**
 * Clean corrupted JSON artifacts from people and albums display text
 * This handles data that was saved with JSON encoding issues
 */
function cleanMetadataDisplayText() {
  const fieldsToClean = ['heirgapr-people-text', 'heirgapr-albums-text'];
  
  fieldsToClean.forEach(fieldId => {
    const element = document.getElementById(fieldId);
    if (!element) return;
    
    const text = element.textContent.trim();
    if (text === '' || text === 'None') return;
    
    // Check for JSON artifacts
    if (text.includes('[') || text.includes('"') || text.includes(']')) {
      let cleanedText = text;
      
      // Handle comma-separated list with corrupted items
      // Example: Cosmo Kramer"], "Elaine Benice"], "Jerry Seinfeld"], scobb
      if (text.includes(',')) {
        // Split by comma and clean each item
        const items = text.split(',').map(item => {
          let cleanedItem = item.trim();
          // Remove leading/trailing brackets, quotes
          cleanedItem = cleanedItem.replace(/^[\["']+/, '').replace(/[\]"']+$/, '');
          return cleanedItem;
        }).filter(item => item.length > 0);  // Remove empty items
        cleanedText = items.join(', ');
      } else {
        // Single item - try JSON array format first
        const jsonMatch = text.match(/^\[(.*)\]$/);
        if (jsonMatch) {
          try {
            const parsed = JSON.parse(text);
            if (Array.isArray(parsed)) {
              cleanedText = parsed.map(item => {
                return String(item).replace(/^[\["]+/, '').replace(/[\]"']+$/, '').trim();
              }).join(', ');
            }
          } catch (e) {
            // Not valid JSON, try manual cleanup
            cleanedText = text
              .replace(/^[\["]+/, '')  // Remove leading brackets/quotes
              .replace(/[\]"']+$/, '') // Remove trailing brackets/quotes
              .trim();
          }
        } else {
          // Not JSON format, just clean stray brackets/quotes
          cleanedText = text
            .replace(/^[\["]+/, '')
            .replace(/[\]"']+$/, '')
            .trim();
        }
      }
      
      // Update the element with cleaned text
      if (cleanedText && cleanedText !== text) {
        element.textContent = cleanedText;
      }
    }
  });
}

// Global variables for conflict detection (accessible from console for testing)
let currentImagePostModified = null; // Store post_modified timestamp for staleness detection

// ========================================
// GLOBAL STATE VARIABLES (accessible to all functions)
// ========================================
const itemsById = new Map();
let page = 1;
let hasMore = true;
let totalImageCount = 0;  // Store total count from API
const currentFilters = { year: 'all', album: 'all', person: 'all', loc: '', collection: 'all', caption: '' };
let currentSort = 'post_date_desc';  // Track current sort order (Upload Date - Newest)
let isSoftDeleted = false;  // Toggle trash mode on/off
let deletedImageCount = 0;  // Cached count of deleted images

// ============================================
// GLOBAL UPLOAD FUNCTIONS (defined outside DOMContentLoaded)
// ============================================
window.uploadQueue = [];

function escapeHtml(text) {
  const div = document.createElement('div');
  div.textContent = text;
  return div.innerHTML;
}

/**
 * Format user display name following the pattern: "First Last" with fallback to user_login
 * Matches the dashboard.js pattern for consistent naming across the app
 * @param {object} user - User object with first_name, last_name, user_login properties
/**
 * Format user display name following the pattern: "First Last" with fallback to user_login
 * Matches the dashboard.js pattern for consistent naming across the app
 * @param {object} user - User object with first_name, last_name, user_name properties
 * @returns {string} Formatted display name
 */
function formatUserDisplayName(user) {
  if (!user) return 'User';
  
  // Use display_name from server (formatted by HEIRGAPR_Core::get_user_display_handle)
  return user.display_name || 'User';
}

function formatFileSize(bytes) {
  if (bytes === 0) return '0 B';
  const k = 1024;
  const sizes = ['B', 'KB', 'MB'];
  const i = Math.floor(Math.log(bytes) / Math.log(k));
  return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
}

window.removeFromQueue = function(idx) {

  window.uploadQueue.splice(idx, 1);
  renderUploadQueueGlobal();
};

function handleFileSelectionGlobal(files) {

  
  // Clear previous upload results when starting fresh
  const importLog = document.getElementById('heirgapr-import-log');
  const processingLogDiv = document.getElementById('heirgapr-processing-log');
  if (importLog) importLog.innerHTML = '';
  if (processingLogDiv) {
    processingLogDiv.classList.add('heirgapr-hidden');
    processingLogDiv.classList.remove('heirgapr-is-visible');
  }
  
  for (let file of files) {
    window.uploadQueue.push({
      file: file,
      name: file.name,
      size: file.size,
      progress: 0,
      status: 'pending'
    });
  }
  if (typeof renderUploadQueueGlobal === 'function') {
    renderUploadQueueGlobal();
  }
}

function renderUploadQueueGlobal() {

  const uploadQueueDiv = document.getElementById('heirgapr-upload-queue');
  const uploadListDiv = document.getElementById('heirgapr-upload-list');
  
  if (!uploadQueueDiv || !uploadListDiv) {

    return;
  }
  
  if (window.uploadQueue.length === 0) {
    uploadQueueDiv.classList.remove('heirgapr-is-visible');
    uploadQueueDiv.classList.add('heirgapr-hidden');
    return;
  }
  
  uploadQueueDiv.classList.add('heirgapr-is-visible');
  uploadQueueDiv.classList.remove('heirgapr-hidden');
  
  // Update count
  const countEl = document.getElementById('heirgapr-queue-count');
  const pluralEl = document.getElementById('heirgapr-queue-plural');
  if (countEl) countEl.textContent = window.uploadQueue.length;
  if (pluralEl) pluralEl.textContent = window.uploadQueue.length !== 1 ? 's' : '';
  

  // Render file list
  uploadListDiv.innerHTML = window.uploadQueue.map((item, idx) => {
    let statusHtml = '';
    if (item.status !== 'pending') {
      let color = item.status === 'success' ? '#059669' : '#dc2626';
      let text = item.status === 'success' ? '✓ Complete' : '✗ ' + (item.error || 'Failed');
      statusHtml = '<p style="margin:0;font-size:11px;color:' + color + ';">' + text + '</p>';
    }
    return '<div class="heirgapr-queue-item" style="display:flex;justify-content:space-between;padding:10px;background:#f9f9f9;border-radius:6px;margin-bottom:8px;align-items:center;">' +
      '<div style="flex:1;">' +
      '<p style="margin:0;font-weight:600;font-size:14px;">' + escapeHtml(item.name) + '</p>' +
      '<p style="margin:0;font-size:12px;color:#666;">' + formatFileSize(item.size) + '</p>' +
      statusHtml +
      '</div>' +
      '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.removeFromQueue(' + idx + ')">Remove</button>' +
      '</div>';
  }).join('');

}

window.handleFileSelection = handleFileSelectionGlobal;
window.renderUploadQueue = renderUploadQueueGlobal;

// Attach upload button listeners immediately (outside DOMContentLoaded so they're always active)
document.addEventListener('click', (e) => {
  // Only check for upload buttons - be very specific
  const btn = e.target.closest('button');
  if (!btn) return;
  
  const isProcessBtn = btn.id === 'heirgapr-upload-start' || btn.textContent.trim() === '➜ Process Files';
  const isClearBtn = btn.id === 'heirgapr-upload-clear' || (btn.textContent.trim() === 'Clear' && btn.closest('#heirgapr-upload-actions'));
  
  if (!isProcessBtn && !isClearBtn) return; // Exit early if not our buttons
  
  if (isProcessBtn) {
    e.preventDefault();
    e.stopPropagation();
    if (window.uploadQueue.length === 0) {
      if (typeof showToast === 'function') {
        showToast('No files to process', 'warning');
      }
      return;
    }
    if (typeof window.handleUploadStart === 'function') {
      window.handleUploadStart();
    } else {
      pendingUploadStart = true;
    }
  }
  
  if (isClearBtn) {
    e.preventDefault();
    e.stopPropagation();
    window.uploadQueue = [];
    
    // Also clear the import log results
    const importLog = document.getElementById('heirgapr-import-log');
    const processingLogDiv = document.getElementById('heirgapr-processing-log');
    if (importLog) importLog.innerHTML = '';
    if (processingLogDiv) processingLogDiv.classList.add('heirgapr-hidden');
    
    if (typeof renderUploadQueueGlobal === 'function') {
      renderUploadQueueGlobal();
    }
  }
});

// Attach queue toggle listener for collapsing/expanding file list
document.addEventListener('click', (e) => {
  const toggle = e.target.closest('#heirgapr-queue-toggle');
  if (!toggle) return;
  
  e.preventDefault();
  e.stopPropagation();
  
  const wrapper = document.getElementById('heirgapr-upload-list-wrapper');
  if (!wrapper) return;
  
  // Toggle the .visible class to show/hide the list
  wrapper.classList.toggle('visible');
  toggle.classList.toggle('open');
});

// ===== SHARING FUNCTIONS (GLOBAL SCOPE - OUTSIDE DOMContentLoaded) =====
// These are defined globally so they're always available when needed

window.loadSharesForDashboard = function(page = 1) {

  
  if (typeof ajax !== 'function') {
    console.error('[Shares] ajax function is NOT available!');
    return;
  }
  
  ajax('heirgapr_list_shares', { page: page })
    .then(res => {
      if (res.success && res.data && res.data.shares && res.data.shares.length > 0) {
        const sharesContainer = document.getElementById('heirgapr-shares-container');
        const noSharesContainer = document.getElementById('heirgapr-no-shares');
        const sharesList = document.getElementById('heirgapr-shares-list');
        
        sharesList.innerHTML = '';
        
        // Store pagination data globally for button handlers
        window.sharesPaginationState = {
          currentPage: res.data.current_page || 1,
          totalPages: res.data.total_pages || 1,
          totalShares: res.data.total_shares || 0,
          perPage: res.data.per_page || 50
        };
        
        res.data.shares.forEach(share => {
          const expiresAt = share.expires_at ? new Date(share.expires_at) : null;
          const isExpired = expiresAt && expiresAt < new Date();
          const createdAt = share.created_at ? new Date(share.created_at) : null;
          
          // Format share type and target combined
          const shareType = share.type.charAt(0).toUpperCase() + share.type.slice(1);
          const shareName = share.target_name || `#${share.target_id}`;
          
          // Format dates without year: MMM D (e.g., "Jan 1")
          const formatDateShort = (date) => {
            if (!date) return null;
            const d = new Date(date);
            return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
          };
          
          const createdStr = formatDateShort(share.created_at) || 'Unknown';
          const expiresStr = formatDateShort(share.expires_at) || 'Never';
          const isExpiredClass = expiresAt && isExpired ? 'heirgapr-share-range-expired' : '';
          
          // Single line date range: "Jan 1 → Jan 8"
          const validRange = expiresStr === 'Never' 
            ? `${createdStr} (no expiry)`
            : `${createdStr} → ${expiresStr}`;
          
          // Build visual element and type info separately for new column layout
          let visualElement = '';
          let typeInfo = '';
          
          if (share.type === 'image') {
            // Image: thumbnail only in first col, type in second
            const thumbPath = share.thumb_path || '';
            visualElement = thumbPath 
              ? `<img src="${thumbPath}" alt="Thumbnail" class="heirgapr-share-thumbnail" data-full-image="${thumbPath}" onclick="window.viewEnlargedThumbnail('${thumbPath}')" style="cursor: pointer;" />`
              : `<span class="heirgapr-share-thumbnail" style="display: flex; align-items: center; justify-content: center; background: #e5e7eb; font-size: 18px; cursor: default;">🖼</span>`;
            typeInfo = `<div class="heirgapr-share-cell-type">Image</div>`;
          } else if (share.type === 'album') {
            // Album: show cover image if available, otherwise badge
            if (share.cover_image_url) {
              visualElement = `<img src="${share.cover_image_url}" alt="Album cover" class="heirgapr-share-thumbnail" style="width:36px;height:36px;object-fit:cover;border-radius:4px;border:1px solid #e5e7eb;cursor:pointer;" onclick="window.viewEnlargedAlbumCover('${share.cover_image_url}', '${shareName}')" title="Click to enlarge" />`;
            } else {
              visualElement = `<div class="heirgapr-type-badge heirgapr-type-badge-album">A</div>`;
            }
            typeInfo = `
              <div class="heirgapr-share-cell-type">Album</div>
              <div class="heirgapr-share-cell-name" title="${shareName}">${shareName}</div>
            `;
          } else if (share.type === 'person') {
            // Person: avatar (or initial badge) in first col, type + name in second
            if (share.avatar_url) {
              visualElement = `<img src="${share.avatar_url}" alt="Avatar" class="heirgapr-share-thumbnail" style="object-fit:cover;" onclick="window.viewEnlargedAvatar('${share.avatar_url}', '${shareName}', true)" title="Click to enlarge" />`;
            } else {
              const initials = window.getPersonInitials(share.first_name, share.last_name, shareName);
              const colorIndex = (typeof window.getConsistentAvatarColorIndex === 'function') 
                ? window.getConsistentAvatarColorIndex(share.target_id)
                : (Math.abs((share.target_id * 73856093) ^ 19349663) % 32) + 1; // Fallback: inline hash function
              const variantClass = initials.length === 1 ? 'heirgapr-avatar-placeholder--single-initial' : 'heirgapr-avatar-placeholder--double-initial';
              const badgeHtml = `<div class="heirgapr-share-thumbnail heirgapr-avatar-placeholder ${variantClass} heirgapr-avatar-color-${colorIndex}" style="display:flex;align-items:center;justify-content:center;font-weight:700;font-size:14px;color:white;" onclick="window.viewEnlargedAvatar(this.outerHTML, '${shareName}', false)" title="Click to enlarge">${initials}</div>`;
              visualElement = badgeHtml;
            }
            typeInfo = `
              <div class="heirgapr-share-cell-type">Person</div>
              <div class="heirgapr-share-cell-name" title="${shareName}">${shareName}</div>
            `;
          }
          
          const row = document.createElement('tr');
          row.innerHTML = `
            <td class="heirgapr-shares-td-icon">
              ${visualElement}
            </td>
            <td class="heirgapr-shares-td-info">
              ${typeInfo}
            </td>
            <td class="heirgapr-shares-td-creator heirgapr-share-cell-secondary">${share.created_by_name || 'Unknown'}</td>
            <td class="heirgapr-shares-td-valid heirgapr-share-range ${isExpiredClass}">${validRange}</td>
            <td class="heirgapr-shares-td-views">
              <span class="heirgapr-badge heirgapr-badge-views">${share.views || 0}</span>
            </td>
            <td class="heirgapr-shares-td-status">
              <span class="heirgapr-badge ${share.is_active ? 'heirgapr-badge-status-active' : 'heirgapr-badge-status-inactive'}">
                ${share.is_active ? 'Active' : 'Inactive'}
              </span>
            </td>
            <td class="heirgapr-shares-td-actions">
              <div class="heirgapr-shares-actions">
                <button class="btn btn-sm btn-outline-primary" onclick="window.copyShareLink('${share.share_url}')" style="font-size: 11px; padding: 4px 8px; line-height: 1.4;">Copy</button>
                <button class="heirgapr-btn-deactivate" onclick="window.revokeShare(${share.id})" style="${share.is_active ? 'display: inline-block;' : 'display: none;'}">Deactivate</button>
                <button class="heirgapr-btn-reactivate" onclick="window.reactivateShare(${share.id})" style="${!share.is_active ? 'display: inline-block;' : 'display: none;'}">Reactivate</button>
              </div>
            </td>
          `;
          sharesList.appendChild(row);
        });
        
        // Remove the heirgapr-hidden class to show the container (bypasses CSS !important specificity)
        sharesContainer.classList.remove('heirgapr-hidden');
        noSharesContainer.style.display = 'none';
        
        // Update pagination UI
        updateSharesPaginationUI(window.sharesPaginationState);
        
        // Update share button disabled state
        window.updateShareButtonVisibility();
      } else {
        const sharesContainer = document.getElementById('heirgapr-shares-container');
        const noSharesContainer = document.getElementById('heirgapr-no-shares');
        
        sharesContainer.classList.add('heirgapr-hidden');
        noSharesContainer.style.display = 'block';
      }
    })
    .catch(err => {
      console.error('[Shares] ERROR calling heirgapr_list_shares:', err);
    });
};

/**
 * Update shares pagination UI
 */
function updateSharesPaginationUI(paginationState) {
  const paginationDiv = document.getElementById('heirgapr-shares-pagination');
  if (!paginationDiv) return;
  
  const prevBtn = document.getElementById('heirgapr-shares-prev-page');
  const nextBtn = document.getElementById('heirgapr-shares-next-page');
  const pageInfo = document.getElementById('heirgapr-shares-page-info');
  
  if (!prevBtn || !nextBtn || !pageInfo) return;
  
  // Disable/enable buttons based on current page
  prevBtn.disabled = paginationState.currentPage <= 1;
  nextBtn.disabled = paginationState.currentPage >= paginationState.totalPages;
  
  // Update page info
  pageInfo.textContent = `Page ${paginationState.currentPage} of ${paginationState.totalPages}`;
  
  // Show pagination if more than 1 page
  if (paginationState.totalPages > 1) {
    paginationDiv.classList.add('show');
  } else {
    paginationDiv.classList.remove('show');
  }
}

window.checkSharesPausedStatus = function() {

  if (typeof ajax !== 'function') {
    console.error('[Shares] ajax function not available');
    return;
  }
  
  // Sync banner toggle and state based on sharing status on initial load
  if (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.sharingEnabled !== undefined) {
    const banner = document.getElementById('heirgapr-sharing-disabled-banner');
    const toggle = document.getElementById('heirgapr-sharing-toggle');
    const toggleText = document.getElementById('heirgapr-sharing-toggle-text');
    
    if (toggle) {
      toggle.checked = heirgaprDashboard.sharingEnabled;
    }
    
    if (toggleText) {
      toggleText.textContent = heirgaprDashboard.sharingEnabled ? 'Disable Sharing' : 'Enable Sharing';
    }
    
    if (banner) {
      banner.classList.toggle('heirgapr-sharing-enabled', heirgaprDashboard.sharingEnabled);
    }
    
    // Hide all share buttons if sharing is disabled
    window.updateShareButtonVisibility();
  }
};

// Update share button disabled state based on sharing enabled status
window.updateShareButtonVisibility = function() {
  const sharingEnabled = typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.sharingEnabled;
  const allShareBtns = document.querySelectorAll('.heirgapr-share-album-btn, .heirgapr-share-person-btn, .heirgapr-share');
  
  allShareBtns.forEach(btn => {
    btn.classList.toggle('heirgapr-share-btn-disabled', !sharingEnabled);
  });
};

// Share action functions
window.copyShareLink = function(url) {
  const temp = document.createElement('textarea');
  temp.value = url;
  temp.style.position = 'fixed';
  temp.style.opacity = '0';
  document.body.appendChild(temp);
  temp.select();
  document.execCommand('copy');
  document.body.removeChild(temp);

};

// Helper to get person initials
window.getPersonInitials = function(firstName, lastName, fallback) {
  if (!firstName && !lastName) return fallback || '?';
  let initials = '';
  if (firstName) initials += firstName.charAt(0).toUpperCase();
  if (lastName) initials += lastName.charAt(0).toUpperCase();
  return initials || fallback || '?';
};

// Modal-based share action functions - GLOBAL SCOPE
window.revokeShare = function(shareId) {
  showConfirmModal(
    'Deactivate Share',
    'Are you sure you want to deactivate this share? People with the link will no longer be able to access it.',
    () => {
      ajax('heirgapr_delete_share', { share_id: shareId })
        .then(res => {
          if (res.success) {
            showToast(heirgaprDashboard.i18n.shareDeactivated, 'success');
            window.loadSharesForDashboard();
          } else {
            showToast(res.data?.message || 'Error revoking share', 'error');
          }
        })
        .catch(err => {
          showToast('Error revoking share', 'error');
        });
    },
    'Deactivate',
    'Cancel',
    'btn-danger'
  );
};

window.reactivateShare = function(shareId) {
  showConfirmModal(
    'Reactivate Share',
    'People will be able to access it again using the share link. This will also extend the expiration date.',
    () => {
      ajax('heirgapr_reactivate_share', { share_id: shareId })
        .then(res => {
          if (res.success) {
            showToast(heirgaprDashboard.i18n.shareReactivated, 'success');
            window.loadSharesForDashboard();
          } else {
            showToast(res.data?.message || 'Error reactivating share', 'error');
          }
        })
        .catch(err => {
          showToast('Error reactivating share', 'error');
        });
    },
    'Reactivate',
    'Cancel',
    'btn-primary'
  );
};

// Share action functions moved to global scope after initializeShares() definition
// See lines ~10103+ for modal-based implementations

window.viewEnlargedThumbnail = function(imageSrc) {
  // Create modal
  const modal = document.createElement('div');
  modal.className = 'heirgapr-thumbnail-modal show';
  modal.innerHTML = `
    <div class="heirgapr-thumbnail-modal-content">
      <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
      <img src="${imageSrc}" alt="Enlarged thumbnail" class="heirgapr-thumbnail-modal-image" />
    </div>
  `;
  
  // Close modal on background click
  modal.addEventListener('click', function(e) {
    if (e.target === modal) {
      modal.remove();
    }
  });
  
  // Close on escape key
  const closeOnEscape = function(e) {
    if (e.key === 'Escape') {
      modal.remove();
      document.removeEventListener('keydown', closeOnEscape);
    }
  };
  document.addEventListener('keydown', closeOnEscape);
  
  document.body.appendChild(modal);
};

/**
 * Show enlarged avatar modal for person shares (image or initials)
 */
window.viewEnlargedAvatar = function(avatarSrc, personName, isImage) {
  // Create modal
  const modal = document.createElement('div');
  modal.className = 'heirgapr-thumbnail-modal show';
  
  if (isImage) {
    // Image avatar - use consistent sizing with other modals
    modal.innerHTML = `
      <div class="heirgapr-thumbnail-modal-content">
        <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
        <div style="display: flex; flex-direction: column; align-items: center; gap: 15px;">
          <img src="${avatarSrc}" alt="Avatar for ${personName}" class="heirgapr-thumbnail-modal-image" style="max-width: 100%;" />
          <p style="margin: 0; font-size: 16px; font-weight: 600; color: #333;">${personName}</p>
        </div>
      </div>
    `;
  } else {
    // Initials badge - extract color class from avatarSrc (which is the full HTML div)
    const tempDiv = document.createElement('div');
    tempDiv.innerHTML = avatarSrc;
    const badgeDiv = tempDiv.firstChild;
    const colorClass = Array.from(badgeDiv.classList).find(c => c.startsWith('heirgapr-avatar-color-')) || 'heirgapr-avatar-color-1';
    const initials = badgeDiv.innerText;
    
    modal.innerHTML = `
      <div class="heirgapr-thumbnail-modal-content">
        <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
        <div style="display: flex; flex-direction: column; align-items: center; gap: 15px;">
          <div class="${colorClass}" style="width: 300px; height: 300px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 100px; font-weight: 700; color: white; box-shadow: 0 4px 12px rgba(0,0,0,0.15);">
            ${initials}
          </div>
          <p style="margin: 0; font-size: 16px; font-weight: 600; color: #333;">${personName}</p>
        </div>
      </div>
    `;
  }
  
  // Close modal on background click
  modal.addEventListener('click', function(e) {
    if (e.target === modal) {
      modal.remove();
    }
  });
  
  // Close on escape key
  const closeOnEscape = function(e) {
    if (e.key === 'Escape') {
      modal.remove();
      document.removeEventListener('keydown', closeOnEscape);
    }
  };
  document.addEventListener('keydown', closeOnEscape);
  
  document.body.appendChild(modal);
};

/**
 * Show enlarged album cover image modal with album name
 */
window.viewEnlargedAlbumCover = function(coverImageUrl, albumName) {
  // Create modal
  const modal = document.createElement('div');
  modal.className = 'heirgapr-thumbnail-modal show';
  
  modal.innerHTML = `
    <div class="heirgapr-thumbnail-modal-content">
      <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
      <div style="display: flex; flex-direction: column; align-items: center; gap: 15px;">
        <img src="${coverImageUrl}" alt="Cover for ${albumName}" class="heirgapr-thumbnail-modal-image" style="max-width: 100%;" />
        <p style="margin: 0; font-size: 16px; font-weight: 600; color: #333;">${albumName}</p>
      </div>
    </div>
  `;
  
  // Close modal on background click
  modal.addEventListener('click', function(e) {
    if (e.target === modal) {
      modal.remove();
    }
  });
  
  // Close on escape key
  const closeOnEscape = function(e) {
    if (e.key === 'Escape') {
      modal.remove();
      document.removeEventListener('keydown', closeOnEscape);
    }
  };
  document.addEventListener('keydown', closeOnEscape);
  
  document.body.appendChild(modal);
};

document.addEventListener('DOMContentLoaded', async function () {

  
  // Error handler to catch any exceptions
  window.addEventListener('error', (event) => {
    console.error('[Gallery.js ERROR]', event.message, event.filename, event.lineno);
  });
  
  // Log function to track execution flow
  const debugPoints = [];
  const logDebug = (point) => {

    debugPoints.push(point);
  };
  
  logDebug('DOMContentLoaded handler started');
  
  // --- TAB SYSTEM (migrated from heirgapr-ui.js) ---
  // Listen for tab navigation clicks
  document.addEventListener('click', (e) => {
    const tab = e.target.closest('[data-heirloom-toggle="tab"]');
    if (!tab) return;

    const target = tab.getAttribute('data-heirloom-target');
    const tabId = tab.getAttribute('id');
    
    // Open the tab
    const targetEl = document.querySelector(target);
    if (!targetEl) return;

    // Get tab group (parent with tabs)
    const tabGroup = tab.closest('[role="tablist"]') || tab.parentElement;
    if (!tabGroup) return;

    // Hide all tabs in this group and remove active state
    const allTabs = tabGroup.querySelectorAll('[data-heirloom-toggle="tab"]');
    const allPanes = document.querySelectorAll('[role="tabpanel"][data-heirloom-pane]');

    allTabs.forEach(t => t.classList.remove('active'));
    allPanes.forEach(p => {
      p.classList.remove('show', 'active', 'fade');
      p.style.display = 'none';
    });

    // Activate selected tab and pane
    tab.classList.add('active');
    targetEl.classList.add('show', 'active', 'fade');
    targetEl.style.display = 'block';

    // Update URL fragment
    if (tabId) {
      const sectionName = tabId.replace('-tab', '');
      window.history.pushState(null, '', '#' + sectionName);
    }
  });

  // Restore tab from URL hash on page load
  window.addEventListener('hashchange', () => {
    const hash = window.location.hash.slice(1);
    if (!hash) return;
    const tabId = hash + '-tab';
    const tabButton = document.getElementById(tabId);
    if (tabButton) {
      const target = tabButton.getAttribute('data-heirloom-target');
      const targetEl = document.querySelector(target);
      if (targetEl) {
        const allTabs = document.querySelectorAll('[data-heirloom-toggle="tab"]');
        const allPanes = document.querySelectorAll('[role="tabpanel"][data-heirloom-pane]');
        allTabs.forEach(t => t.classList.remove('active'));
        allPanes.forEach(p => {
          p.classList.remove('show', 'active', 'fade');
          p.style.display = 'none';
        });
        tabButton.classList.add('active');
        targetEl.classList.add('show', 'active', 'fade');
        targetEl.style.display = 'block';
      }
    }
  });

  // All gallery logic, variables, and event listeners will be restored here.

  // ===== UPLOAD HANDLER - MUST RUN BEFORE GRID CHECK =====
  // This runs even if there's no gallery grid (e.g., on dashboard pages)
  
  // Set up nonce for AJAX requests
  if (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.nonce) {
    window.heirgapr_admin_nonce = heirgaprDashboard.nonce;
  } else {
    const nonceInput = document.getElementById('heirgapr-admin-nonce');
    if (nonceInput) {
      window.heirgapr_admin_nonce = nonceInput.value;
    }
  }
  
  // DOM elements for upload
  const uploadStartBtn = document.getElementById('heirgapr-upload-start');
  const uploadClearBtn = document.getElementById('heirgapr-upload-clear');
  const progressFill = document.getElementById('heirgapr-progress-fill');
  const progressText = document.getElementById('heirgapr-progress-text');
  const successCount = document.getElementById('heirgapr-success-count');
  const errorCount = document.getElementById('heirgapr-error-count');
  const importLog = document.getElementById('heirgapr-import-log');
  const toggleDetailsBtn = document.getElementById('heirgapr-toggle-details');
  const processingLogDiv = document.getElementById('heirgapr-processing-log');

  // Ensure import log is hidden on page load
  if (importLog) {
    importLog.classList.add('heirgapr-hidden');
    importLog.classList.remove('heirgapr-is-visible');
  }

  /**
   * Convert HEIC/HEIF to JPEG using createImageBitmap() (modern browsers)
   * If browser doesn't support it, upload as-is and let server handle it
   */
  async function convertHeicToJpeg(file) {
    // Not HEIC/HEIF - no conversion needed
    if (file.type !== 'image/heic' && file.type !== 'image/heif') {
      return { success: true, blob: null, error: null };
    }

    try {
      // Use createImageBitmap - works in Safari, Chrome, Firefox for HEIC
      const imageBitmap = await createImageBitmap(file);
      
      // Convert to JPEG via canvas
      const canvas = document.createElement('canvas');
      canvas.width = imageBitmap.width;
      canvas.height = imageBitmap.height;
      
      const ctx = canvas.getContext('2d');
      ctx.drawImage(imageBitmap, 0, 0);
      
      // Convert to blob
      const blob = await new Promise(resolve => {
        canvas.toBlob(resolve, 'image/jpeg', 0.95);
      });
      
      return { success: true, blob: blob, error: null };
      
    } catch (error) {
      // Browser can't convert - just upload HEIC as-is
      // Server or WordPress will handle it
      return { success: true, blob: null, error: null };
    }
  }

  window.handleUploadStart = async function() {
    
    const uploadUrl = heirgaprDashboard?.ajax;
    
    if (!uploadUrl) {
      console.error('[ERROR] AJAX URL not available');
      return;
    }
    
    // Switch to Step 2: hide Step 1, show Step 2, scroll to top
    const step1 = document.getElementById('heirgapr-upload-step-1');
    const step2 = document.getElementById('heirgapr-upload-step-2');
    
    if (step1) {
      step1.scrollIntoView({ behavior: 'smooth', block: 'start' });
      step1.classList.add('heirgapr-hidden');
      step1.classList.remove('heirgapr-is-visible');
    }
    if (step2) {
      step2.classList.remove('heirgapr-hidden');
      step2.classList.add('heirgapr-is-visible');
    }
    
    uploadStartBtn.disabled = true;
    uploadClearBtn.disabled = true;
    
    let successCount_val = 0;
    let errorCount_val = 0;
    
    // Add loading animation to progress text
    if (progressText) {
      progressText.classList.add('is-loading');
    }
    
    // Helper function
    const escape = (text) => {
      const div = document.createElement('div');
      div.textContent = text;
      return div.innerHTML;
    };
    
    if (importLog) importLog.innerHTML = '';
    if (processingLogDiv) processingLogDiv.classList.remove('heirgapr-hidden');
    if (toggleDetailsBtn) toggleDetailsBtn.style.display = 'inline-block';

    // PRE-PROCESS HEIC FILES: Convert to JPEG or mark for error
    for (let i = 0; i < window.uploadQueue.length; i++) {
      const item = window.uploadQueue[i];
      
      if (item.file.type === 'image/heic' || item.file.type === 'image/heif') {
        try {
          const result = await convertHeicToJpeg(item.file);
          
          if (!result.success) {
            // Only mark as error if success is explicitly false
            item.status = 'error';
            item.error = result.error || 'Could not process HEIC file';
            errorCount_val++;
            console.error('[Upload] HEIC conversion error:', item.name, result.error);
            if (importLog) {
              importLog.innerHTML += '<div style="padding:8px;border-left:4px solid #dc2626;background:#fef2f2;margin-bottom:4px;"><strong>✗ ' + escape(item.name) + '</strong><br><small>' + escape(result.error) + '</small></div>';
            }
          } else if (result.blob) {
            // Conversion successful - use converted JPEG
            const newFileName = item.name.replace(/\.heic$/i, '.jpg').replace(/\.heif$/i, '.jpg');
            item.file = new File([result.blob], newFileName, { type: 'image/jpeg' });
            item.name = newFileName;
          } else {
            // success: true but blob: null = browser can't convert, upload HEIC as-is
          }
        } catch (error) {
          // Unexpected error during conversion
          item.status = 'error';
          item.error = 'Unexpected error during conversion: ' + error.message;
          errorCount_val++;
          console.error('[Upload] Unexpected error converting HEIC:', item.name, error);
          if (importLog) {
            importLog.innerHTML += '<div style="padding:8px;border-left:4px solid #dc2626;background:#fef2f2;margin-bottom:4px;"><strong>✗ ' + escape(item.name) + '</strong><br><small>Unexpected error during conversion</small></div>';
          }
        }
      }
    }
    
    for (let i = 0; i < window.uploadQueue.length; i++) {
      const item = window.uploadQueue[i];
      
      // Skip items that already have errors (e.g., HEIC conversion failed)
      if (item.status === 'error') {
        continue;
      }
      
      const percent = Math.round((i / window.uploadQueue.length) * 100);
      
      if (progressFill) {
        progressFill.style.width = percent + '%';
        progressFill.textContent = percent + '%';
      }
      if (progressText) {
        progressText.textContent = 'Uploading: ' + (i + 1) + ' of ' + window.uploadQueue.length;
      }
      
      try {
        const formData = new FormData();
        formData.append('action', 'heirgapr_upload_file');
        formData.append('security', window.heirgapr_admin_nonce);
        formData.append('file', item.file);
        
        // Add destination collection and album
        const collectionSelect = document.getElementById('heirgapr-destination-collection');
        const albumSelect = document.getElementById('heirgapr-destination-album');
        if (collectionSelect) {
          formData.append('collection_id', collectionSelect.value || 0);
        }
        if (albumSelect) {
          formData.append('album_id', albumSelect.value || 0);
        }
        
        const response = await fetch(uploadUrl, {
          method: 'POST',
          body: formData
        });
        
        const result = await response.json();
        
        if (result.success) {
          item.status = 'success';
          successCount_val++;
          if (importLog) {
            importLog.innerHTML += '<div style="padding:8px;border-left:4px solid #059669;background:#ecfdf5;margin-bottom:4px;"><strong>✓ ' + escape(item.name) + '</strong></div>';
          }
        } else {
          item.status = 'error';
          errorCount_val++;
          console.error('[Upload] Server error for', item.name, ':', result);
          if (importLog) {
            const errMsg = result.data && result.data.message ? result.data.message : (result.message || 'Unknown error');
            console.log('[Upload] Error message displayed:', errMsg);
            importLog.innerHTML += '<div style="padding:8px;border-left:4px solid #dc2626;background:#fef2f2;margin-bottom:4px;"><strong>✗ ' + escape(item.name) + '</strong><br><small>' + escape(errMsg) + '</small></div>';
          }
        }
      } catch (error) {
        item.status = 'error';
        errorCount_val++;
        if (importLog) {
          importLog.innerHTML += '<div style="padding:8px;border-left:4px solid #dc2626;background:#fef2f2;margin-bottom:4px;"><strong>✗ ' + escape(item.name) + '</strong><br><small>Network error</small></div>';
        }
      }
    }
    
    // Update counters once after all uploads complete
    if (successCount) successCount.textContent = successCount_val;
    if (errorCount) errorCount.textContent = errorCount_val;
    
    if (progressFill) {
      progressFill.style.width = '100%';
      progressFill.textContent = '100%';
    }
    if (progressText) {
      progressText.textContent = 'Complete!';
      // Remove glow when complete
      progressText.classList.remove('is-loading');
    }
    
    // Show the "Upload Again" button (use inline style to override any hidden classes)
    const uploadAgainSection = document.getElementById('heirgapr-upload-again-section');
    if (uploadAgainSection) {
      uploadAgainSection.style.display = 'block';
      uploadAgainSection.style.visibility = 'visible';
    }
    
    uploadStartBtn.disabled = false;
    uploadClearBtn.disabled = false;
  };

  if (pendingUploadStart && window.uploadQueue.length > 0) {
    window.handleUploadStart();
    pendingUploadStart = false;
  }

  // ===== END UPLOAD HANDLER =====

  // Upload Again button - reset for next upload
  document.addEventListener('click', (e) => {
    try {
      const uploadAgainBtn = e.target.closest('#heirgapr-upload-again');
      if (!uploadAgainBtn) return;
      
      console.log('[Upload Again] Button clicked');
      
      // Reset progress bar and stats
      const progressFill = document.getElementById('heirgapr-progress-fill');
      const progressText = document.getElementById('heirgapr-progress-text');
      const successCount = document.getElementById('heirgapr-success-count');
      const errorCount = document.getElementById('heirgapr-error-count');
      
      if (progressFill) {
        progressFill.textContent = '0%';
        progressFill.style.width = '0%';
      }
      if (progressText) {
        progressText.textContent = 'Starting...';
        // Remove glow
        progressText.classList.remove('is-loading');
      }
      if (progressText) {
        progressText.textContent = 'Starting...';
      }
      if (successCount) successCount.textContent = '0';
      if (errorCount) errorCount.textContent = '0';
      
      // Hide and clear the import log
      const importLog = document.getElementById('heirgapr-import-log');
      if (importLog) {
        importLog.classList.add('heirgapr-hidden');
        importLog.classList.remove('heirgapr-is-visible');
        importLog.innerHTML = '';
      }
      
      // Reset toggle details button text
      const toggleDetailsBtn = document.getElementById('heirgapr-toggle-details');
      if (toggleDetailsBtn) {
        toggleDetailsBtn.textContent = 'Show Details';
      }
      
      // Switch back to Step 1: hide Step 2, show Step 1, scroll to top
      const step1 = document.getElementById('heirgapr-upload-step-1');
      const step2 = document.getElementById('heirgapr-upload-step-2');
      
      if (step1) {
        step1.scrollIntoView({ behavior: 'smooth', block: 'start' });
        step1.classList.remove('heirgapr-hidden');
        step1.classList.add('heirgapr-is-visible');
      }
      if (step2) {
        step2.classList.add('heirgapr-hidden');
        step2.classList.remove('heirgapr-is-visible');
      }
      
      // Clear the upload queue and hide it
      window.uploadQueue = [];
      const uploadQueueDiv = document.getElementById('heirgapr-upload-queue');
      if (uploadQueueDiv) {
        uploadQueueDiv.classList.add('heirgapr-hidden');
        uploadQueueDiv.classList.remove('heirgapr-is-visible');
      }
      if (typeof renderUploadQueueGlobal === 'function') {
        renderUploadQueueGlobal();
      }
    } catch (err) {
      // Silently handle Upload Again button errors
    }
  });

  // DOM elements: define FIRST so all functions can use them
  const grid = document.getElementById('heirgapr-grid');
  
  // Skip gallery initialization if grid doesn't exist (e.g., login prompt page)
  if (!grid) {
    return;
  }

  // Load standard field visibility settings on page load
  applyStandardFieldsVisibility();
  
  // Set up checkbox event delegation - this persists even if modal manipulates DOM
  ensureCheckboxListeners();
  
  const moreBtn = document.getElementById('heirgapr-more');
  const resultTitle = document.getElementById('heirgapr-gallery-result-title');
  const gridSizeSlider = document.getElementById('heirgapr-grid-size');

  // --- Gallery variables are now defined globally (around line 1500) so all functions can access them ---


  // --- If this is a public share, set filters based on share type ---
  if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareTargetId > 0) {
    if (window.HEIRLOOM_LIMITS.shareType === 'album') {
      currentFilters.album = window.HEIRLOOM_LIMITS.shareTargetId;
    } else if (window.HEIRLOOM_LIMITS.shareType === 'person') {
      currentFilters.person = window.HEIRLOOM_LIMITS.shareTargetId;
    }
  }

  // --- Load saved slider position from user preference ---
  if (gridSizeSlider) {
    try {
      await loadGallerySliderPosition();
    } catch (err) {
    }
  }

  // --- Load saved sort order from user preference ---
  try {
    await loadGallerySortOrder();
  } catch (err) {
  }

  // --- Load and apply appearance settings ---
  try {
    await loadAppearanceSettings();
  } catch (err) {
  }

  // --- Apply filter field visibility based on admin settings ---
  applyFilterFieldsVisibility();

  // --- Load and inject gallery footer ---
  try {
    await loadAndInjectFooter();
  } catch (err) {
    console.error('[Gallery.js] Footer injection error:', err);
  }

  // --- Setup footer modal trigger ---
  document.addEventListener('click', (e) => {
    const trigger = e.target.closest('.heirgapr-footer-modal-trigger');
    if (trigger) {
      e.preventDefault();
      heirgapr_open_request_access_modal();
    }
  });

  // --- Load images on page load (AFTER all initialization is complete) ---
  if (grid) {
    // Add classes for public shares to trigger appropriate CSS styling
    if (window.HEIRLOOM_LIMITS?.isPublicAccess) {
      const appEl = grid.closest('.heirgapr-app');
      if (appEl) {
        if (window.HEIRLOOM_LIMITS?.shareType === 'image') {
          appEl.classList.add('heirloom-public-share-single');
        } else if (window.HEIRLOOM_LIMITS?.shareType === 'album') {
          appEl.classList.add('heirloom-public-share-album');
        } else if (window.HEIRLOOM_LIMITS?.shareType === 'person') {
          appEl.classList.add('heirloom-public-share-person');
        }
      }
    }

    load(true).then(() => {
      // NOTE: For single-image shares, the image is now displayed prominently in the grid
      // No need to auto-open modal - the image is already the focal point
      // Users can still click the image to open modal if desired
    }).catch(err => {
      console.error('[Gallery] Error loading gallery for shared image:', err);
    });
  }

  // --- Event delegation for Edit buttons (for albums/people in main modal) ---
  document.addEventListener('click', (e) => {
    if (e.target.id === 'heirgapr-edit-albums-btn' && activeId) {
      e.preventDefault();
      openAlbumsPeopleManager('albums', activeId);
    } else if (e.target.id === 'heirgapr-edit-people-btn' && activeId) {
      e.preventDefault();
      openAlbumsPeopleManager('people', activeId);
    }
  });

  // --- Modal elements: update to match markup IDs ---
  const modal = document.getElementById('heirgapr-modal');
  const modalImg = document.getElementById('heirgapr-modal-img');
  const modalTitle = document.getElementById('heirgapr-modal-title');
  const modalMeta = document.getElementById('heirgapr-modal-meta');
  const modalClose = document.getElementById('heirgapr-close');
  const modalPrev = document.getElementById('heirgapr-nav-prev');
  const modalNext = document.getElementById('heirgapr-nav-next');
  let activeId = null;
  let currentImageDeleted = false;  // Track if the currently open image has been deleted
  let isLoadingModalData = false;   // Flag to prevent navigation during data loading
  let isImageLoading = false;       // Flag to track if image is still loading
  let currentLoadingImageId = null; // Track WHICH image is currently loading (ignore stale load/error events)
  let lastNavigatedId = null;       // Track last image navigated to (prevent duplicate loads)
  let lastNavigationTime = 0;       // For debouncing rapid navigation
  let pendingModalRequest = null;   // AbortController for cancelling pending metadata requests
  let errorModalOpen = false;       // Prevent cascading error modals

  // --- Manager Modal Event Handlers ---
  function openAlbumsPeopleManager(type, imageId) {
    // Create modal if it doesn't exist yet
    if (!albumsPeopleManagerModal) {
      albumsPeopleManagerModal = createAndAttachAlbumsPeopleManagerModal();
    }
    
    managerType = type;
    managerImageId = imageId;
    managerSelectedItems = [];
    pendingNewItems = [];  // Reset pending items for new modal session
    
    const title = type === 'albums' ? 'Manage Albums' : 'Manage People';
    const searchField = document.getElementById('heirgapr-manager-search');
    const listDiv = document.getElementById('heirgapr-manager-list');
    const newItemInput = document.getElementById('heirgapr-manager-new-item');
    const availableLabel = document.querySelector('#heirgapr-manager-available-section .heirgapr-manager-section-label');
    const createLabel = document.querySelector('#heirgapr-manager-create-section .heirgapr-manager-section-label');
    
    // Update modal title
    document.getElementById('heirgapr-manager-title').textContent = title;
    
    // Update section labels based on type
    const pluralType = type === 'albums' ? 'Albums' : 'People';
    const singularType = type === 'albums' ? 'Album' : 'Person';
    availableLabel.textContent = `Available ${pluralType}`;
    createLabel.textContent = `Add New ${singularType}`;
    
    // Update search and create input placeholders based on type
    searchField.placeholder = `Search ${pluralType.toLowerCase()}...`;
    if (type === 'albums') {
      newItemInput.placeholder = 'e.g., Family Vacation';
    } else {
      newItemInput.placeholder = '';
    }
    
    // Clear and fetch all items
    listDiv.innerHTML = '<p style="color: #999; text-align: center;">Loading...</p>';
    searchField.value = '';
    newItemInput.value = '';
    
    // Fetch existing albums/people and current assignments for this image
    const action = type === 'albums' ? 'heirgapr_search_albums' : 'heirgapr_search_people';
    ajax(action, { search: '', image_id: managerImageId }).then(res => {
      // Check for auth/permission errors first
      if (handleAjaxError(res)) {
        listDiv.innerHTML = '<p style="color:red;">Authentication error. Please log in again.</p>';
        return;
      }
      
      if (!res.success) {
        listDiv.innerHTML = '<p style="color:red;">Error loading items</p>';
        return;
      }
      
      const items = type === 'albums' ? (res.data.albums || []) : (res.data.people || []);
      const currentItems = type === 'albums' ? (res.data.current_albums || []) : (res.data.current_people || []);
      
      // Refresh currentImagePostModified to prevent staleness conflicts
      if (res.data.post_modified) {
        currentImagePostModified = res.data.post_modified;
      }
      
      renderManagerList(items, currentItems);
    });
    
    // Show modal with .show class
    albumsPeopleManagerModal.classList.add('show');
  }
  
  function updateSelectedPreview() {
    const previewDiv = document.getElementById('heirgapr-manager-selected-preview');
    if (!previewDiv) return; // Element no longer exists
    if (managerSelectedItems.length === 0) {
      previewDiv.innerHTML = '<p style="margin: 0; color: #999; font-size: 13px;">No items selected</p>';
    } else {
      previewDiv.innerHTML = managerSelectedItems.map(item => {
        // Ensure item is a string and not an array or object
        // Also handle any residual JSON artifacts
        let displayName = item;
        if (typeof item !== 'string') {
          displayName = String(item);
        }
        // Remove any leading quotes or brackets if they appear (defensive)
        displayName = displayName.replace(/^[\["]+/, '').replace(/[\]"']+$/, '');
        return `<span class="heirgapr-manager-selected-tag">${displayName}</span>`;
      }).join('');
    }
  }

  function renderManagerList(items, currentItems) {
    const listDiv = document.getElementById('heirgapr-manager-list');
    if (!items || items.length === 0) {
      listDiv.innerHTML = '<p style="color:#999; padding: 10px; text-align: center;">No items found</p>';
      return;
    }
    
    // Clean currentItems in case they have corrupted names from the database
    const cleanCurrentItems = currentItems.map(name => {
      let cleanName = String(name).trim();
      cleanName = cleanName.replace(/^[\["']+/, '').replace(/[\]"']+$/, '');
      return cleanName;
    });
    
    listDiv.innerHTML = items.map(item => {
      // Ensure item.name is a clean string (remove JSON artifacts if present)
      let cleanName = item.name;
      if (typeof cleanName !== 'string') {
        cleanName = String(cleanName);
      }
      cleanName = cleanName.trim().replace(/^[\["']+/, '').replace(/[\]"']+$/, '');
      
      const isSelected = managerSelectedItems.includes(cleanName) || cleanCurrentItems.includes(cleanName);
      if (isSelected && !managerSelectedItems.includes(cleanName)) {
        managerSelectedItems.push(cleanName);
      }
      return `
        <label>
          <input type="checkbox" class="heirgapr-manager-checkbox" value="${cleanName}" ${isSelected ? 'checked' : ''} />
          <span>${cleanName}</span>
        </label>
      `;
    }).join('');
    
    // Attach change listeners
    document.querySelectorAll('.heirgapr-manager-checkbox').forEach(checkbox => {
      checkbox.addEventListener('change', () => {
        if (checkbox.checked && !managerSelectedItems.includes(checkbox.value)) {
          managerSelectedItems.push(checkbox.value);
        } else if (!checkbox.checked) {
          managerSelectedItems = managerSelectedItems.filter(item => item !== checkbox.value);
        }
        updateSelectedPreview();
      });
    });
    
    // Update preview after rendering
    updateSelectedPreview();
  }
  
  // --- Custom fields caching ---
  let cachedCustomFields = null;  // Cache field definitions globally
  let customFieldsRendered = false;  // Track if we've already rendered field inputs
  let currentLockMode = null;  // Track current lock mode ('trash', 'public', 'no_capability', or null for normal)

  // --- Unsaved changes tracking for modal ---
  let modalFormState = {};
  let initialAlbums = [];
  let initialPeople = [];
  let initialCustomFieldValues = {}; // Track initial custom field values
  let hasUnsavedChanges = false;
  let initialDateMode = 'year'; // Track if we started in year-only or full-date mode
  
  function captureInitialFormState() {

    // Systematically capture ALL rendered edit fields
    modalFormState = {};
    
    // Find all editable fields in the modal form
    const editFields = document.querySelectorAll('.heirgapr-field-edit');

    
    editFields.forEach((fieldDiv, index) => {
      // Extract field key from the div's id (heirgapr-field-{key})
      const fieldMatch = fieldDiv.id.match(/^heirgapr-field-(.+)$/);
      if (!fieldMatch) {

        return;
      }
      const fieldKey = fieldMatch[1];

      
      // Handle different field types
      if (fieldKey === 'albums' || fieldKey === 'people') {
        // For taxonomies, these are now managed via manager modal
        // Store the current text display value
        const textSpan = fieldDiv.querySelector(`#heirgapr-${fieldKey}-text`);
        if (textSpan) {
          modalFormState[fieldKey] = textSpan.textContent.trim() === 'None' ? '' : textSpan.textContent;

        }
      } else if (fieldKey === 'date') {
        // For date, capture year, full date, and mode
        // Try hardcoded IDs first (standard date field), then fall back to dynamic selectors (custom fields)
        const yearInput = fieldDiv.querySelector('#heirgapr-year-edit') || fieldDiv.querySelector('input[type="number"]');
        const dateInput = fieldDiv.querySelector('#heirgapr-date-edit') || fieldDiv.querySelector('input[type="date"]');
        initialDateMode = getCurrentDateMode();
        // Store both values plus which mode is active
        // We'll only compare the active mode in hasFormChanged()
        modalFormState.date = {
          year: yearInput?.value || '',
          fullDate: dateInput?.value || '',
          mode: initialDateMode  // 'year' or 'full'
        };

      } else {
        // For text, textarea, select, etc - find input/select/textarea
        const input = fieldDiv.querySelector('input, textarea, select');
        if (input) {
          modalFormState[fieldKey] = input.value || '';

        }
      }
    });
    
    // Don't capture initial albums/people from pills anymore - manager modal handles this
    initialAlbums = [];
    initialPeople = [];
    
    // Capture initial custom field values
    initialCustomFieldValues = {};
    if (cachedCustomFields && Array.isArray(cachedCustomFields)) {
      cachedCustomFields.forEach(field => {
        const inputElement = document.getElementById(`heirgapr-custom-${field.slug}`);
        if (inputElement) {
          initialCustomFieldValues[field.slug] = inputElement.value || '';

        }
      });
    }
    
    hasUnsavedChanges = false;


  }
  
  function getCurrentDateMode() {
    // Try hardcoded ID first (standard date field), then fall back to dynamic selector (custom fields)
    const hardcodedFull = document.getElementById('heirgapr-date-full-section');
    if (hardcodedFull?.classList.contains('heirgapr-visible')) {
      return 'full';
    }
    
    // Fall back to dynamic selector for custom fields
    const dynamicFull = document.querySelector('[id^="heirgapr-date-full-section"][class*="heirgapr-visible"]');
    if (dynamicFull) {
      return 'full';
    }
    
    return 'year';
  }
  
  function initializeDateToggle() {
    // Find date toggle buttons and sections
    // Try hardcoded IDs first (standard date field), then dynamic selectors (custom fields)
    const dateYearSection = document.getElementById('heirgapr-date-year-section') || document.querySelector('[id^="heirgapr-date-year-section"]');
    const dateFullSection = document.getElementById('heirgapr-date-full-section') || document.querySelector('[id^="heirgapr-date-full-section"]');
    const dateTabs = document.querySelectorAll('.heirgapr-date-tabs .heirgapr-date-tab');
    
    // If we don't have the toggle UI, skip initialization
    if (!dateYearSection || !dateFullSection || dateTabs.length === 0) {
      return;
    }
    
    // Add click listeners to toggle buttons
    dateTabs.forEach(button => {
      button.addEventListener('click', function(e) {
        e.preventDefault();
        
        const mode = this.dataset.mode;
        
        // Remove active class from all tabs
        dateTabs.forEach(tab => tab.classList.remove('heirgapr-date-tab-active'));
        
        // Add active class to clicked tab
        this.classList.add('heirgapr-date-tab-active');
        
        // Show/hide sections based on mode
        if (mode === 'year') {
          dateYearSection.classList.add('heirgapr-visible');
          dateFullSection.classList.remove('heirgapr-visible');
        } else if (mode === 'full') {
          dateYearSection.classList.remove('heirgapr-visible');
          dateFullSection.classList.add('heirgapr-visible');
        }
        
        // Mark form as changed
        hasUnsavedChanges = hasFormChanged();
      });
    });
  }
  
  function initializeAlbumsAndPeople() {
    // No longer needed - albums/people now managed via modal dialog
    // This function is kept for compatibility but does nothing
  }
  
  function hasFormChanged() {
    // Check if date mode changed from initial
    const currentMode = getCurrentDateMode();
    if (currentMode !== initialDateMode) {

      return true;
    }
    
    // Systematically check all rendered edit fields
    const editFields = document.querySelectorAll('.heirgapr-field-edit');


    
    for (const fieldDiv of editFields) {
      // Extract field key from the div's id (heirgapr-field-{key})
      const fieldMatch = fieldDiv.id.match(/^heirgapr-field-(.+)$/);
      if (!fieldMatch) {

        continue;
      }
      const fieldKey = fieldMatch[1];

      
      // Get original value from modalFormState
      const originalValue = modalFormState[fieldKey];
      if (originalValue === undefined) {

        continue;
      }
      
      // Handle different field types
      if (fieldKey === 'albums' || fieldKey === 'people') {

        continue;
      } else if (fieldKey === 'date') {
        // For date, only compare the currently active mode
        const yearInput = fieldDiv.querySelector('input[type="number"]');
        const dateInput = fieldDiv.querySelector('input[type="date"]');
        const currentYear = yearInput?.value || '';
        const currentFullDate = dateInput?.value || '';
        const initialYear = modalFormState.date?.year || '';
        const initialFullDate = modalFormState.date?.fullDate || '';
        



        
        // Only check the field that's in active mode
        if (currentMode === 'year') {
          if (currentYear !== initialYear) {

            return true;
          }
        } else {
          if (currentFullDate !== initialFullDate) {

            return true;
          }
        }
      } else {
        // For text, textarea, select, etc - compare current vs initial
        const input = fieldDiv.querySelector('input, textarea, select');
        const currentValue = input?.value || '';

        if (input && currentValue !== originalValue) {

          return true;
        }
      }
    }
    
    // Check if custom field values changed
    // Check if custom field values changed (use window versions if set by addon)
    const customFields = window.cachedCustomFields || cachedCustomFields;
    const customInitialValues = window.initialCustomFieldValues || initialCustomFieldValues;
    
    if (customFields && Array.isArray(customFields)) {
      for (const field of customFields) {
        const inputElement = document.getElementById(`heirgapr-custom-${field.slug}`);
        if (inputElement) {
          let currentValue = '';
          let initialValue = customInitialValues[field.slug] || '';
          
          // Handle different field types
          if (field.type === 'checkbox') {
            currentValue = inputElement.checked ? '1' : '';
          } else {
            currentValue = inputElement.value || '';
          }
          
          if (currentValue !== initialValue) {

            return true;
          }
        }
      }
    }
    

    return false;
  }
  
  function onPillsChanged() {
    hasUnsavedChanges = hasFormChanged();
  }
  
  function updateLimitDisplay() {
    // Fetch fresh limits from server
    ajax('heirgapr_get_limits', {})
      .then(res => {
        if (!res.success || !res.data) return;
        
        const limits = res.data;
        
        // Update albums
        const albCount = document.getElementById('heirgapr-limit-albums-count');
        const albBar = document.getElementById('heirgapr-limit-albums-bar');
        const albWarning = document.getElementById('heirgapr-limit-albums-warning');
        
        if (albCount) {
          albCount.textContent = limits.currentAlbums;
        }
        
        if (albBar) {
          const albPercent = Math.min(100, Math.round((limits.currentAlbums / limits.maxAlbums) * 100));
          albBar.style.width = albPercent + '%';
          albBar.className = 'heirgapr-limit-fill heirgapr-limit-fill--' + 
            (albPercent >= 100 ? 'danger' : (albPercent >= 80 ? 'warning' : 'success'));
        }
        
        if (albWarning) {
          if (limits.currentAlbums >= limits.maxAlbums) {
            albWarning.classList.remove('heirgapr-hidden');
          } else {
            albWarning.classList.add('heirgapr-hidden');
          }
        } else {

        }
        
        // Update people
        const peopCount = document.getElementById('heirgapr-limit-people-count');
        const peopBar = document.getElementById('heirgapr-limit-people-bar');
        const peopWarning = document.getElementById('heirgapr-limit-people-warning');
        
        if (peopCount) {
          peopCount.textContent = limits.currentPeople + ' / ' + limits.maxPeople;
        }
        
        if (peopBar) {
          const peopPercent = Math.min(100, Math.round((limits.currentPeople / limits.maxPeople) * 100));
          peopBar.style.width = peopPercent + '%';
          peopBar.className = 'heirgapr-limit-fill heirgapr-limit-fill--' + 
            (peopPercent >= 100 ? 'danger' : (peopPercent >= 80 ? 'warning' : 'success'));
        }
        
        if (peopWarning) {
          if (limits.currentPeople >= limits.maxPeople) {
            peopWarning.classList.remove('heirgapr-hidden');
          } else {
            peopWarning.classList.add('heirgapr-hidden');
          }
        } else {

        }
      })
      .catch(err => {
        // Silently handle error
      });
  }
  
  // Expose to global scope so heirloom.php can call it
  window.updateLimitDisplay = updateLimitDisplay;
  
  function showUnsavedChangesDialog(onDiscard, onCancel) {
    const existingDialog = document.getElementById('heirgapr-unsaved-dialog');
    if (existingDialog) existingDialog.remove();
    
    ModalSystem.create({
      type: 'danger',
      title: 'Unsaved Changes',
      message: 'You have unsaved changes to this photo. Do you want to discard them?',
      confirmLabel: 'Discard Changes',
      callbacks: {
        onConfirm: () => {
          onDiscard();
          return true;
        },
        onCancel: () => {
          onCancel?.();
        }
      }
    }).id = 'heirgapr-unsaved-dialog';
  }

  // --- Gallery variables are now defined at GLOBAL SCOPE (around line 1500) before DOMContentLoaded ---

  // --- Helper: determine if in compact (small image) mode ---
  function isCompactMode() {
    return gridSizeSlider && parseInt(gridSizeSlider.value) < 170;
  }

  /**
   * Format gallery tile metadata intelligently
   * Respects field visibility + actual content, avoiding empty fields
   * Returns object with {line1, line2} or {line1} if no line 2
   * 
   * @param {Object} item - Gallery image data (year, title, location, caption)
   * @returns {Object} {line1: string, line2: string|null}
   */
  function formatTileMetadata(item) {
    // Helper: Check if a field is visible in admin settings
    const isFieldVisible = (fieldSlug) => {
      if (!window.STANDARD_FIELDS_VISIBILITY) return true;
      return window.STANDARD_FIELDS_VISIBILITY[fieldSlug] !== false;
    };
    
    // Helper: Check if field has actual content (not empty/null/0 for years)
    const hasContent = (value, isYear = false) => {
      if (isYear) return value > 0; // Year valid if > 0 (exclude 0 and negatives)
      return value && String(value).trim().length > 0;
    };
    
    const metaParts = { line1: null, line2: null };
    
    // Build LINE 1: Year + Title (both on same line, separated by •)
    const line1Parts = [];
    if (isFieldVisible('date') && hasContent(item.year, true)) {
      line1Parts.push(String(item.year));
    }
    if (isFieldVisible('title') && hasContent(item.title)) {
      line1Parts.push(item.title);
    }
    if (line1Parts.length > 0) {
      metaParts.line1 = line1Parts.join(' • ');
    }
    
    // Build LINE 2: Location first priority, then Caption as fallback
    if (isFieldVisible('location') && hasContent(item.location)) {
      metaParts.line2 = item.location;
    } else if (isFieldVisible('caption') && hasContent(item.caption)) {
      metaParts.line2 = item.caption;
    }
    
    return metaParts;
  }

  // Format metadata for public share single-image view
  // Returns array of field objects: { label, value }
  // Uses field metadata from PHP (HEIRLOOM_PUBLIC_SHARE_FIELDS) to dynamically format fields
  function formatPublicShareMetadata(item) {
    const hasContent = (value) => {
      return value && String(value).trim().length > 0;
    };
    
    const allFields = [];
    
    // Get field metadata from PHP
    const standardFieldMetadata = window.HEIRLOOM_PUBLIC_SHARE_FIELDS || {};
    const customFieldMetadata = window.HEIRLOOM_PUBLIC_SHARE_CUSTOM_FIELDS || {};
    
    // Special map of field keys to how to extract their values from item
    const fieldValueGetters = {
      'title': () => hasContent(item.title) ? item.title : null,
      
      'date': () => {
        // Date field: check for full date first (heirgapr_full_date flag), fallback to year
        // Use heirgapr_date (full date) or heirgapr_year (year only)
        if (item.heirgapr_full_date && hasContent(item.heirgapr_date)) {
          // Return full date (already formatted as YYYY-MM-DD)
          return item.heirgapr_date;
        }
        if (item.heirgapr_year > 0) {
          return String(item.heirgapr_year);  // Just year like "2023"
        }
        return null;
      },
      
      'location': () => hasContent(item.location) ? item.location : null,
      
      'caption': () => hasContent(item.caption) ? item.caption : null,
      
      'certainty': () => {
        // Certainty is already stored as readable label (e.g., "Pretty sure", "Guess")
        return hasContent(item.certainty) ? item.certainty : null;
      },
      
      'camera': () => {
        if (!item.camera || !Array.isArray(item.camera)) return null;
        const cameraStr = item.camera.filter(c => c).join(', ');
        return hasContent(cameraStr) ? cameraStr : null;
      },
      
      'people': () => {
        if (!item.people || !Array.isArray(item.people) || item.people.length === 0) return null;
        return item.people.join(', ');
      },
      
      'albums': () => {
        if (!item.albums || !Array.isArray(item.albums) || item.albums.length === 0) return null;
        return item.albums.join(', ');
      }
    };
    
    // Build array of all fields with position info for sorting
    const fieldsToSort = [];
    
    // Add custom fields with position="above"
    Object.keys(customFieldMetadata).forEach(slugKey => {
      const customField = customFieldMetadata[slugKey];
      if (customField.position === 'above') {
        const customValue = item.custom?.[slugKey];
        if (hasContent(customValue)) {
          fieldsToSort.push({
            label: customField.label,
            value: String(customValue),
            positionGroup: 0,  // 0 = above
            orderInGroup: customField.order || 0
          });
        }
      }
    });
    
    // Add standard fields (always in the middle)
    const sortedStandardKeys = Object.keys(standardFieldMetadata)
      .sort((a, b) => standardFieldMetadata[a].order - standardFieldMetadata[b].order);
    
    sortedStandardKeys.forEach(fieldKey => {
      const fieldDef = standardFieldMetadata[fieldKey];
      const getter = fieldValueGetters[fieldKey];
      
      if (getter) {
        const value = getter();
        if (value) {
          fieldsToSort.push({
            label: fieldDef.label,
            value: String(value),
            positionGroup: 1,  // 1 = standard (middle)
            orderInGroup: fieldDef.order || 0
          });
        }
      }
    });
    
    // Add custom fields with position="below"
    Object.keys(customFieldMetadata).forEach(slugKey => {
      const customField = customFieldMetadata[slugKey];
      if (customField.position === 'below') {
        const customValue = item.custom?.[slugKey];
        if (hasContent(customValue)) {
          fieldsToSort.push({
            label: customField.label,
            value: String(customValue),
            positionGroup: 2,  // 2 = below
            orderInGroup: customField.order || 0
          });
        }
      }
    });
    
    // Sort: first by positionGroup, then by orderInGroup within each group
    fieldsToSort.sort((a, b) => {
      if (a.positionGroup !== b.positionGroup) {
        return a.positionGroup - b.positionGroup;
      }
      return a.orderInGroup - b.orderInGroup;
    });
    
    // Extract just label and value for the final array
    fieldsToSort.forEach(field => {
      allFields.push({
        label: field.label,
        value: field.value
      });
    });
    
    return allFields;
  }

  // --- Helper: get max columns ---
  function getMaxGridSize() {
    // Cap at 10 columns
    if (!grid) return 100;
    const gridWidth = grid.offsetWidth || window.innerWidth;
    return Math.max(50, Math.min(parseInt(gridSizeSlider.value), Math.floor(gridWidth / 10)));
  }

  // --- Modal navigation: update nav button states ---
  function updateModalNavButtons() {
    const ids = getCurrentImageIds();
    const currentIndex = ids.indexOf(activeId);
    if (modalPrev) modalPrev.disabled = (currentIndex <= 0);
    if (modalNext) modalNext.disabled = (currentIndex >= ids.length - 1);
  }

  /**
   * Disable nav buttons during data loading to prevent race conditions
   * Re-enable them after custom fields are populated
   */
  function disableNavButtonsDuringLoad() {
    if (modalPrev) modalPrev.disabled = true;
    if (modalNext) modalNext.disabled = true;
  }

  function enableNavButtonsAfterLoad() {
    updateModalNavButtons(); // Re-enable based on current position
  }

  // --- Modal navigation ---
  function getCurrentImageIds() {
    if (!grid) return [];
    return Array.from(grid.children).map(tile => tile.dataset.id);
  }
  function navigateModal(direction) {
    if (!activeId) return;
    
    // GUARD: Prevent navigation while modal data or image is loading
    // Block if either metadata is loading OR image is loading
    if (isLoadingModalData || isImageLoading) {
      return;
    }
    
    // DEBOUNCE: Prevent rapid repeated navigation calls (min 500ms between attempts)
    // This is aggressive to prevent server overload when spamming navigation buttons
    const now = Date.now();
    if (now - lastNavigationTime < 500) {
      return;
    }
    lastNavigationTime = now;
    
    // Check for unsaved changes (either flag set OR form values changed)
    // Skip this check in read-only mode (indicated by the heirgapr-modal-state-readonly class)
    const modalMeta = document.getElementById('heirgapr-modal-meta');
    const isEditMode = modalMeta?.classList.contains('heirgapr-modal-state-edit');
    const hasChanges = (hasUnsavedChanges || hasFormChanged());
    

    
    if (hasChanges && isEditMode) {

      const ids = getCurrentImageIds();
      const currentIndex = ids.indexOf(String(activeId));
      if (currentIndex === -1) return;
      let newIndex = direction === 'next' ? currentIndex + 1 : currentIndex - 1;
      if (newIndex < 0 || newIndex >= ids.length) return;
      
      // Validate with server that image still exists before prompting
      // If it's been deleted, no point asking about unsaved changes
      ajax('heirgapr_validate_image', { id: activeId })
        .then(res => {
          if (res.success && res.data?.exists) {
            // Image still exists, show unsaved changes dialog
            showUnsavedChangesDialog(() => {
              // User confirmed discard - proceed with navigation
              openModal(ids[newIndex]);
            });
          } else {
            // Image no longer exists, navigate without prompting
            currentImageDeleted = true;
            openModal(ids[newIndex]);
          }
        })
        .catch(() => {
          // Validation call failed, assume image still exists
          showUnsavedChangesDialog(() => {
            openModal(ids[newIndex]);
          });
        });
      return;
    }
    
    const ids = getCurrentImageIds();
    const currentIndex = ids.indexOf(String(activeId));
    if (currentIndex === -1) return;
    let newIndex = direction === 'next' ? currentIndex + 1 : currentIndex - 1;
    if (newIndex >= 0 && newIndex < ids.length) {
      openModal(ids[newIndex]);
    } else {
    }
  }

  // ===================================================
  // NEW METADATA RENDERING SYSTEM (April 2026)
  // ===================================================
  // This function loads and renders all metadata fields via AJAX
  // from the new PHP rendering system. It replaces all manual
  // field population logic with a single clean call.
  // ===================================================

  /**
   * Load and render metadata fields via AJAX
   * This calls the new PHP rendering endpoint which handles:
   * - Visibility logic (edit vs read-only)
   * - Empty field hiding based on settings
   * - Proper field ordering and grouping
   * 
   * @param {number} imageId - The post ID of the heirloom_image
   * @returns {Promise} - Resolves when metadata is loaded and rendered
   */
  async function loadMetadataFieldsViaAJAX(imageId, isTrashMode = false) {
    try {
      // Call new AJAX endpoint to render metadata section
      // Pass trash mode state so PHP can render appropriately
      const response = await ajax('heirgapr_render_metadata_section', { 
        image_id: imageId,
        is_trash_mode: isTrashMode ? 1 : 0
      });
      
      if (!response.success || !response.data?.html) {
        return;
      }
      
      // Insert rendered HTML into the modal form
      const modalMeta = document.getElementById('heirgapr-modal-meta');
      if (!modalMeta) {
        return;
      }
      
      // Find and remove old metadata wrapper (the div with heirgapr-modal-state-* class)
      // The new PHP output wraps everything in <div class="heirgapr-modal-state-edit/readonly">
      const oldWrapper = modalMeta.querySelector('[class*="heirgapr-modal-state-"]');
      if (oldWrapper) {
        oldWrapper.remove();
      }
      
      // Also remove old standard fields section if it exists (legacy)
      const oldStandardSection = modalMeta.querySelector('#heirgapr-standard-fields-section');
      if (oldStandardSection) {
        oldStandardSection.remove();
      }
      
      // Get the actions div (where buttons are)
      const actionsDiv = modalMeta.querySelector('.heirgapr-actions');
      
      // Insert new metadata HTML before the actions
      if (actionsDiv) {
        actionsDiv.insertAdjacentHTML('beforebegin', response.data.html);
      } else {
        // If no actions found, append to form
        modalMeta.insertAdjacentHTML('beforeend', response.data.html);
      }
      
      // Clean any corrupted display text for people and albums
      cleanMetadataDisplayText();
      
    } catch (error) {
      // AJAX load failed - metadata not available
    }
  }

  // --- Open modal with image and meta ---
  async function openModal(id) {

    
    let item = itemsById.get(String(id));
    
    // Special handling for public shares: if item not in itemsById, fetch it from server
    if (!item && window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareType === 'image') {
      try {
        const response = await ajax('heirgapr_get_image_for_share', { 

        });
        if (response.success && response.data) {
          item = response.data;
        } else {
          console.error('[openModal] AJAX failed:', response);
        }
      } catch (err) {
        console.error('[openModal] Exception fetching shared image:', err);
      }
    }
    
    if (!item || !modal || !modalImg) {
      return;
    }
    
    const imageId = String(id);
    
    // GUARD: Don't reload if we're already loading this exact image
    if (lastNavigatedId === imageId && isLoadingModalData) {
      return;
    }
    
    // Cancel any previous pending metadata request before starting a new one
    if (pendingModalRequest) {
      pendingModalRequest.abort();
    }
    pendingModalRequest = new AbortController();
    
    activeId = imageId;
    lastNavigatedId = imageId;
    
    // Close any existing error modals from previous failed loads
    // This prevents stacking error modals
    const existingErrorModals = document.querySelectorAll('.heirgapr-modal');
    existingErrorModals.forEach(m => {
      // Only close modals that contain "Error" in title (avoid closing main gallery modal)
      const titleEl = m.querySelector('.heirgapr-modal-header span');
      if (titleEl && titleEl.textContent.includes('Error')) {
        // Find and click the close button to properly dismiss it
        const closeBtn = m.querySelector('[aria-label="Close"]');
        if (closeBtn) closeBtn.click();
      }
    });
    
    // Reset error modal flag for this new image
    errorModalOpen = false;
    
    // SET loading flag IMMEDIATELY to block navigation during async operations
    // This prevents race conditions from rapid clicking of nav buttons
    isLoadingModalData = true;
    
    // CRITICAL: Reset engagement state so comments section is hidden and metadata is shown
    if (modalMeta) {
      modalMeta.classList.remove('heirgapr-engagement-active');
    }
    
    // Disable nav buttons immediately to prevent rapid-clicking race conditions
    disableNavButtonsDuringLoad();
    
    // Reset deleted flag when opening a new image
    currentImageDeleted = false;
    
    // Store post_modified timestamp for conflict detection on save
    currentImagePostModified = item.post_modified || null;
    
    // Expose to window for debugging in console
    window.currentImagePostModified = currentImagePostModified;
    window.activeId = activeId;
    
    const ids = getCurrentImageIds();
    modal.classList.add('show');
    modal.style.display = '';   // Reset to default/visible
    modal.style.zIndex = '';    // Reset z-index to CSS default (9999 from gallery.css)
    modal.style.pointerEvents = 'auto';  // Make modal interactive again
    
    // Ensure grid is behind modal and clicks pass through to modal
    if (grid) {
      grid.style.pointerEvents = 'none';  // Clicks on grid area will pass through to modal
      grid.style.zIndex = 'auto';
    }
    
    // Remove all read-only display elements from previous image
    // This ensures fresh display elements are created for the new image when we lock
    const displayElementIds = [
      'heirgapr-caption-display', 'heirgapr-title-display', 'heirgapr-date-display', 
      'heirgapr-location-display', 'heirgapr-albums-display', 'heirgapr-people-display',
      'heirgapr-modal-title-display', 'heirgapr-trash-actions'
    ];
    displayElementIds.forEach(id => {
      const el = document.getElementById(id);
      if (el) el.remove();
    });
    
    // Remove engagement-expanded element from previous image to prevent persistence
    const oldEngagementExpanded = document.getElementById('heirgapr-engagement-expanded');
    if (oldEngagementExpanded) {
      oldEngagementExpanded.remove();
    }
    
    // Show image loader and set up load handlers
    const loader = document.getElementById('heirgapr-modal-loader');
    if (loader) {
      loader.classList.remove('heirgapr-hidden');
    }
    
    // Track which image we're loading (to ignore stale load/error events from previous navigations)
    currentLoadingImageId = id;
    
    // Set up image load event handlers
    const handleImageLoaded = function() {
      // CRITICAL: Only process if this is the image we're currently trying to load
      // Ignore stale events from previous rapid navigation attempts
      if (id !== currentLoadingImageId) {
        // Still unlock navigation even for stale events
        isImageLoading = false;
        return;
      }
      
      if (loader) {
        loader.classList.add('heirgapr-hidden');
      }
      // Mark image as loaded
      isImageLoading = false;
      // Remove handlers to avoid duplicate calls
      modalImg.removeEventListener('load', handleImageLoaded);
      modalImg.removeEventListener('error', handleImageError);
    };
    
    const handleImageError = function() {
      // CRITICAL: Only process if this is the image we're currently trying to load
      // Ignore stale events from previous rapid navigation attempts
      if (id !== currentLoadingImageId) {
        // Still unlock navigation even for stale events - this is critical!
        // Otherwise old image errors will lock up the modal forever
        isImageLoading = false;
        return;
      }
      
      if (loader) {
        loader.classList.add('heirgapr-hidden');
      }
      // Mark image as loaded (even on error, to re-enable navigation)
      isImageLoading = false;
      // Remove handlers to avoid duplicate calls
      modalImg.removeEventListener('load', handleImageLoaded);
      modalImg.removeEventListener('error', handleImageError);
    };
    
    // Remove any previous event listeners
    modalImg.removeEventListener('load', handleImageLoaded);
    modalImg.removeEventListener('error', handleImageError);
    
    // Add new event listeners
    modalImg.addEventListener('load', handleImageLoaded);
    modalImg.addEventListener('error', handleImageError);
    
    // Mark image as loading before setting src
    isImageLoading = true;
    
    // Set the image source
    modalImg.src = item.full || item.thumb;

    modalImg.alt = item.title || `Photo ${id}`;
    
    // Track view event - available in all versions
    // Track both logged-in users and public share visitors
    const viewerType = window.HEIRLOOM_LIMITS?.isPublicAccess ? 'share_link' : 'user';
    const trackingParams = {
      image_id: activeId,
      viewer_type: viewerType
    };
    
    // Add share_id if viewing via shared link
    if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareId) {
      trackingParams.share_id = window.HEIRLOOM_LIMITS.shareId;
    }
    
    ajax('heirgapr_track_image_view', trackingParams)
      .catch(err => {
        // Silently handle error
      });
    
    // Refresh limits from server when modal opens
    // Skip for public shares - limits are already set in PHP
    if (!window.HEIRLOOM_LIMITS?.isPublicAccess) {
      ajax('heirgapr_get_limits', {})
        .then(res => {
          if (res.success && res.data) {
            // CRITICAL: Merge response into existing limits to preserve properties like isPro
            // Don't replace the entire object as that loses properties not in the response
            window.HEIRLOOM_LIMITS = { ...window.HEIRLOOM_LIMITS, ...res.data };
          }
        })
        .catch(err => {
          // Silently handle error
        });
    }
    
    if ('inert' in modal) {
      modal.inert = false;
    }
    modal.removeAttribute('aria-hidden');
    
    // DISABLE nav buttons during async loading to prevent race conditions from rapid clicking
    disableNavButtonsDuringLoad();
    
    // ===== NEW SYSTEM: Load modal data via unified endpoint =====
    // Calls heirgapr_get_modal_data which returns { fields, context, values }
    // renderModalFromEndpoint() handles all field rendering
    renderModalFromEndpoint(item.id, isSoftDeleted).then(() => {
      // Initialize date toggle UI if present
      initializeDateToggle();
      
      // Initialize albums/people pills + autocomplete FIRST (render pills)
      // This must happen BEFORE captureInitialFormState so pills are rendered
      initializeAlbumsAndPeople();
      
      // Capture initial form state AFTER all pills are rendered
      // This ensures the initial state includes populated albums/people
      captureInitialFormState();
      attachFormChangeListeners();
      
      // NOW apply read-only locking AFTER all fields (standard & custom) are rendered
      applyModalReadOnlyLocking();
      
      // RE-ENABLE nav buttons after loading is complete
      enableNavButtonsAfterLoad();
      
      // CLEAR loading flag - navigation is now safe
      isLoadingModalData = false;
    }).catch(err => {

      // Still initialize albums/people and capture state even if rendering failed
      // Initialize date toggle UI if present
      initializeDateToggle();
      
      // Initialize albums/people (may be useful even if rendering failed)
      try {
        initializeAlbumsAndPeople();
      } catch (e) {

      }
      
      // Capture state after initialization attempt
      captureInitialFormState();
      attachFormChangeListeners();
      
      // Still apply read-only locking even if rendering failed
      applyModalReadOnlyLocking();
      
      // RE-ENABLE nav buttons even on error
      enableNavButtonsAfterLoad();
      
      // CLEAR loading flag - navigation is now safe even on error
      isLoadingModalData = false;
    });
    
    // --- Set download link to current modal image ---
    const downloadLink = document.getElementById('heirgapr-download');
    if (downloadLink) {
      downloadLink.onclick = (e) => {
        e.preventDefault();
        e.stopPropagation();
        const modalImg = document.getElementById('heirgapr-modal-img');
        if (!modalImg || !modalImg.src) {

          return;
        }
        const fileName = item.title ? item.title + '.jpg' : 'photo.jpg';
        const link = document.createElement('a');
        link.href = modalImg.src;
        link.download = fileName;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
      };
    }
    updateModalNavButtons();
    
    // Fetch and store the current field structure hash for stale-data detection
    // This hash will be included when user saves metadata to detect concurrent field structure changes
    if (window.heirgapr && window.heirgapr.hooks) {
      ajax('heirgapr_get_field_structure_hash', {}).then(res => {
        if (res && res.success && res.data) {
          window.currentFieldStructureHash = res.data.hash;
        }
      }).catch(err => {
        // Silently handle if addon is inactive
      });
    }
    
    // Reset delete button state for the new image
    const deleteBtn = document.getElementById('heirgapr-delete');
    if (deleteBtn) {
      deleteBtn.disabled = false;
      deleteBtn.textContent = 'Delete';
    }
    
    // === Render engagement section (likes & comments) ===
    // Refresh limits to get latest engagement settings from dashboard
    await refreshHeirloomLimits();
    // Pass isSoftDeleted to determine trash mode (currentLockMode not set yet)
    renderEngagementSection(activeId, currentImageDeleted, isSoftDeleted ? 'trash' : null);
  }
  
  // --- Unlock modal fields when exiting trash mode ---
  function unlockModalForNormalMode() {
    // Show title input and link again
    const titleInput = document.getElementById('heirgapr-modal-title');
    const titleLink = document.getElementById('heirgapr-add-title-link');
    const titleLabel = document.getElementById('heirgapr-modal-title-label');
    const titleDisplay = document.getElementById('heirgapr-modal-title-display');
    
    if (titleDisplay) titleDisplay.classList.add('heirgapr-hidden');
    
    if (titleInput) {
      if (titleInput.value) {
        // Has a title - show input, hide link
        titleLink?.classList.add('heirgapr-hidden');
        titleLabel?.classList.remove('heirgapr-hidden');
        titleInput.classList.remove('heirgapr-hidden');
      } else {
        // No title - show link, hide input
        titleLink?.classList.remove('heirgapr-hidden');
        titleLabel?.classList.add('heirgapr-hidden');
        titleInput.classList.add('heirgapr-hidden');
      }
    }
    
    // Remove caption display and show textarea
    const capInput = document.getElementById('heirgapr-cap');
    const capDisplay = document.getElementById('heirgapr-caption-display');
    if (capDisplay) capDisplay.remove();
    if (capInput) capInput.classList.remove('heirgapr-hidden');
    
    // Show date tabs and sections again (respecting fullDatesEnabled setting)
    const dateYearSection = document.getElementById('heirgapr-date-year-section') || document.querySelector('[id^="heirgapr-date-year-section"]');
    const dateFullSection = document.getElementById('heirgapr-date-full-section') || document.querySelector('[id^="heirgapr-date-full-section"]');
    const dateHelperFull = document.getElementById('heirgapr-date-helper-full');
    const dateDisplay = document.getElementById('heirgapr-date-display');
    
    // Remove the read-only date display if it exists
    if (dateDisplay) dateDisplay.remove();
    
    // Show/hide date sections based on fullDatesEnabled
    if (fullDatesEnabled) {
      // Show both sections - user can switch between year-only and full date
      if (dateYearSection) dateYearSection.classList.remove('heirgapr-hidden');
      if (dateFullSection) dateFullSection.classList.remove('heirgapr-hidden');
      if (dateHelperFull) dateHelperFull?.classList.remove('heirgapr-hidden');
    } else {
      // Hide both sections - user can only enter year
      if (dateYearSection) dateYearSection.classList.add('heirgapr-hidden');
      if (dateFullSection) dateFullSection.classList.add('heirgapr-hidden');
      if (dateHelperFull) dateHelperFull.classList.add('heirgapr-hidden');
    }
    
    // Restore year helper text visibility
    const dateHelperYear = document.getElementById('heirgapr-date-helper-year');
    if (dateHelperYear) dateHelperYear.classList.remove('heirgapr-hidden');
    
    // Re-enable both date inputs and restore sections to normal state
    const dateInput = document.getElementById('heirgapr-date-edit');
    const yearInput = document.getElementById('heirgapr-year-edit');
    
    // Show and enable both inputs
    if (dateInput) {
      dateInput.classList.remove('heirgapr-hidden');
      dateInput.disabled = false;
      dateInput.style.opacity = '1';
      dateInput.style.cursor = 'auto';
    }
    if (yearInput) {
      yearInput.classList.remove('heirgapr-hidden');
      yearInput.disabled = false;
      yearInput.style.opacity = '1';
      yearInput.style.cursor = 'auto';
    }
    
    // Restore section visibility to whatever was set before locking
    // (the tab buttons handle this, or it defaults to year section)
    dateYearSection?.classList.remove('heirgapr-hidden');
    dateFullSection?.classList.remove('heirgapr-hidden');
    
    // Unlock location field - show input and remove display
    const locInput = document.getElementById('heirgapr-loc-edit');
    const locDisplay = document.getElementById('heirgapr-location-display');
    if (locDisplay) locDisplay.remove();
    if (locInput) {
      locInput.classList.remove('heirgapr-hidden');
      locInput.disabled = false;
    }
    
    // Show certainty field again
    const certField = document.getElementById('heirgapr-field-certainty');
    if (certField) certField.classList.remove('heirgapr-hidden');
    
    // Show albums input and remove display
    const albumsInputEl = document.getElementById('heirgapr-albums-edit');
    const albumsDisplay = document.getElementById('heirgapr-albums-display');
    if (albumsDisplay) albumsDisplay.remove();
    if (albumsInputEl) {
      const albumWrapper = albumsInputEl.closest('.heirgapr-album-tag-wrapper');
      if (albumWrapper) albumWrapper.classList.remove('heirgapr-hidden');
    }
    
    // Show people input and remove display
    const peopleInputEl = document.getElementById('heirgapr-people-edit');
    const peopleDisplay = document.getElementById('heirgapr-people-display');
    if (peopleDisplay) peopleDisplay.remove();
    if (peopleInputEl) {
      const peopleWrapper = peopleInputEl.closest('.heirgapr-people-tag-wrapper');
      if (peopleWrapper) peopleWrapper.classList.remove('heirgapr-hidden');
    }
    
    // Show help text again
    const helpTexts = document.querySelectorAll('.heirgapr-help-text');
    helpTexts.forEach(el => el.classList.remove('heirgapr-hidden'));
    
    // Show action buttons
    const saveBtn = document.getElementById('heirgapr-save');
    const deleteBtn = document.getElementById('heirgapr-delete');
    const downloadBtn = document.getElementById('heirgapr-download');
    const rotateBtn = document.getElementById('heirgapr-rotate');
    [saveBtn, deleteBtn, downloadBtn, rotateBtn].forEach(el => {
      if (el) el.classList.remove('heirgapr-hidden');
    });
    
    // Remove trash action buttons
    const trashActions = document.getElementById('heirgapr-trash-actions');
    if (trashActions) trashActions.remove();
    
    // === Unlock custom metadata fields ===
    if (cachedCustomFields && cachedCustomFields.length > 0) {
      cachedCustomFields.forEach(field => {
        const input = document.getElementById(`heirgapr-custom-${field.slug}`);
        const display = document.getElementById(`heirgapr-custom-display-${field.slug}`);
        
        if (display) {
          display.remove();
        }
        
        if (input) {
          input.classList.remove('heirgapr-hidden');
          input.disabled = false;
        }
      });
    }
  }
  
  // --- Apply read-only locking after all fields (standard + custom) are rendered ---
  function applyModalReadOnlyLocking() {
    // Determine read-only mode based on capability, trash, and public access
    const canEditMetadata = userHasCapability('can_edit_photo_metadata');
    const isPublicAccess = window.HEIRLOOM_LIMITS?.isPublicAccess;
    const emptyFieldDisplay = window.appearanceSettings?.empty_field_display || 'show_dash';
    



    
    // Determine resolved mode based on checks - PUBLIC access takes priority
    if (isPublicAccess) {
      currentLockMode = 'public';
    } else if (isSoftDeleted) {
      currentLockMode = 'trash';
    } else if (!canEditMetadata) {
      currentLockMode = 'no_capability';
    } else {
      currentLockMode = null;
    }
    

    
    // Apply mode-specific logic
    if (currentLockMode === 'no_capability') {
      lockModalForReadOnlyMode('no_capability');
      // === HIDE EMPTY FIELDS IN READ-ONLY MODE ===
      enforceHideEmptyFieldsSetting();
    } else if (currentLockMode === 'trash') {
      lockModalForReadOnlyMode('trash');
      // === HIDE EMPTY FIELDS IN READ-ONLY MODE ===
      enforceHideEmptyFieldsSetting();
    } else if (currentLockMode === 'public') {

      
      // Hide editing buttons in public access mode
      const saveBtn = document.getElementById('heirgapr-save');
      const deleteBtnToHide = document.getElementById('heirgapr-delete');
      const rotateBtn = document.getElementById('heirgapr-rotate');
      const downloadBtn = document.getElementById('heirgapr-download');
      const shareBtn = document.getElementById('heirgapr-share');
      
      if (saveBtn) saveBtn.style.display = 'none';
      if (deleteBtnToHide) deleteBtnToHide.style.display = 'none';
      if (rotateBtn) rotateBtn.style.display = 'none';
      if (downloadBtn) downloadBtn.style.display = 'none';
      if (shareBtn) shareBtn.style.display = 'none';
      
      // Hide engagement container (likes/comments)
      const engagementContainer = document.getElementById('heirgapr-engagement-container');
      if (engagementContainer) {
        engagementContainer.style.display = 'none';
      }
      
      // === CUSTOM FIELDS: Static versions will display automatically ===
      // Custom fields now render both edit (heirgapr-field-edit) and static (heirgapr-field-static) versions
      // CSS handles showing/hiding them based on modal state
      
      // === HIDE EMPTY FIELDS IN PUBLIC READ-ONLY MODE ===
      enforceHideEmptyFieldsSetting();
      
      // Standard field markup is already rendered as static divs from PHP
      // Custom field static versions are now rendered by addon JS
    } else {
      // === NORMAL EDIT MODE: ALL FIELDS VISIBLE ===
      // Do NOT hide empty fields in edit mode - user needs to see them to populate values
      unlockModalForNormalMode();
    }
  }
  
  // --- MASTER FUNCTION: Enforce hide empty fields setting across ALL fields ---
  // This systematically checks every field and hides empty ones if setting='hide'
  // Ensures both field Container AND label are hidden together
  function enforceHideEmptyFieldsSetting() {
    const setting = window.appearanceSettings?.empty_field_display || 'show_dash';

    
    // Get standard fields container
    const standardFieldsSection = document.getElementById('heirgapr-standard-fields-section');
    if (standardFieldsSection) {
      const fieldContainers = standardFieldsSection.querySelectorAll('.heirgapr-field');

      
      fieldContainers.forEach(fieldContainer => {
        const isEmpty = isFieldEmpty(fieldContainer);
        const fieldId = fieldContainer.id || 'unknown';
        
        if (isEmpty && setting === 'hide') {

          fieldContainer.classList.add('heirgapr-hidden');
          // Explicitly hide any label inside the field too (ensures label + value disappear together)
          const label = fieldContainer.querySelector('label');
          if (label) label.classList.add('heirgapr-hidden');
        } else {

          fieldContainer.classList.remove('heirgapr-hidden');
          // Remove hidden class from label as well
          const label = fieldContainer.querySelector('label');
          if (label) label.classList.remove('heirgapr-hidden');
        }
      });
    }
    
    // Get custom fields containers (above and below)
    const aboveContainer = document.getElementById('heirgapr-section-above');
    const belowContainer = document.getElementById('heirgapr-section-below');
    [aboveContainer, belowContainer].forEach(container => {
      if (!container) return;
      
      const customFieldContainers = container.querySelectorAll('.heirgapr-field');

      
      customFieldContainers.forEach(fieldContainer => {
        const isEmpty = isFieldEmpty(fieldContainer);
        const fieldId = fieldContainer.id || 'unknown';
        
        if (isEmpty && setting === 'hide') {

          fieldContainer.classList.add('heirgapr-hidden');
          // Explicitly hide any label inside the field too (ensures label + value disappear together)
          const label = fieldContainer.querySelector('label');
          if (label) label.classList.add('heirgapr-hidden');
        } else {

          fieldContainer.classList.remove('heirgapr-hidden');
          // Remove hidden class from label as well
          const label = fieldContainer.querySelector('label');
          if (label) label.classList.remove('heirgapr-hidden');
        }
      });
    });
  }
  
  // --- Helper: Determine if a field container is empty ---
  function isFieldEmpty(fieldContainer) {
    // Check for static div content (public mode fields)
    const staticDiv = fieldContainer.querySelector('.heirgapr-field-static-inline');
    if (staticDiv) {
      const content = staticDiv.textContent.trim();
      // If it's empty string or just the dash placeholder
      return !content || content === '—';
    }
    
    // Check for input fields (edit mode fields)
    const input = fieldContainer.querySelector('input[type="text"], input[type="number"], input[type="date"]');
    if (input) {
      return !input.value || input.value.trim() === '';
    }
    
    // Check for textarea fields
    const textarea = fieldContainer.querySelector('textarea');
    if (textarea) {
      return !textarea.value || textarea.value.trim() === '';
    }
    
    // Check for select fields
    const select = fieldContainer.querySelector('select');
    if (select) {
      return !select.value || select.value === '';
    }
    
    // Check for tag wrappers (albums, people)
    const tagWrapper = fieldContainer.querySelector('.heirgapr-album-tags, .heirgapr-people-tags');
    if (tagWrapper) {
      const tags = tagWrapper.querySelectorAll('.tag');
      return tags.length === 0;
    }
    
    // Fallback: check if container has meaningful text
    const textContent = fieldContainer.textContent.trim();
    return !textContent || textContent === '—' || textContent.length === 0;
  }
  
  // --- Helper: Check if empty field should be hidden based on appearance setting ---
  function shouldHideEmptyFieldInReadOnly(fieldElement, isEmpty) {
    const setting = window.appearanceSettings?.empty_field_display || 'show_dash';
    const fieldId = fieldElement?.id || fieldElement?.className || 'unknown';
    
    if (setting === 'hide' && isEmpty) {

      // Hide the entire .heirgapr-field container (including label)
      fieldElement.classList.add('heirgapr-hidden');
      return true;
    }
    

    // Show the entire .heirgapr-field container
    fieldElement.classList.remove('heirgapr-hidden');
    return false;
  }
  
  // --- Lock modal fields in read-only mode (trash, no_capability, public) ---
  // Dynamically handles ALL standard fields using STANDARD_FIELDS_CONFIG
  // Does not assume hardcoded field IDs or types
  function lockModalForReadOnlyMode(mode = 'trash') {
    const setting = window.appearanceSettings?.empty_field_display || 'show_dash';

    
    // Field ID mapping: standardField key → HTML container ID
    const fieldMap = {
      'title': 'heirgapr-field-title',
      'caption': 'heirgapr-field-caption',
      'date': 'heirgapr-field-date',
      'location': 'heirgapr-field-location',
      'certainty': 'heirgapr-field-certainty',
      'albums': 'heirgapr-field-albums',
      'people': 'heirgapr-field-people'
    };
    
    // Mapping of field type → how to check if empty, what inputs to hide
    const fieldTypeHandlers = {
      'title': {
        isEmpty: () => !document.getElementById('heirgapr-modal-title')?.value,
        hide: () => {
          const input = document.getElementById('heirgapr-modal-title');
          const link = document.getElementById('heirgapr-add-title-link');
          if (input) input.classList.add('heirgapr-hidden');
          if (link) link.classList.add('heirgapr-hidden');
        },
        getValue: () => document.getElementById('heirgapr-modal-title')?.value || '',
        createDisplay: (value) => {
          const display = document.getElementById('heirgapr-modal-title-display') || 
                         (() => { const el = document.createElement('h4'); el.id = 'heirgapr-modal-title-display'; el.className = 'heirgapr-hidden heirgapr-modal-title-display'; return el; })();
          return display;
        },
        setDisplay: (display, value) => {
          display.textContent = value || '—';
          display.classList.remove('heirgapr-hidden');
        },
        hideDisplay: (display) => display.classList.add('heirgapr-hidden')
      },
      'caption': {
        isEmpty: () => !document.getElementById('heirgapr-cap')?.value,
        hide: () => document.getElementById('heirgapr-cap')?.classList.add('heirgapr-hidden'),
        getValue: () => document.getElementById('heirgapr-cap')?.value || '',
        createDisplay: (value) => {
          let display = document.getElementById('heirgapr-caption-display');
          if (!display) {
            display = document.createElement('div');
            display.id = 'heirgapr-caption-display';
            display.className = 'heirgapr-field-static';
            document.getElementById('heirgapr-cap')?.parentElement?.appendChild(display);
          }
          return display;
        },
        setDisplay: (display, value) => {
          display.textContent = value || '—';
          display.classList.remove('heirgapr-hidden');
        },
        hideDisplay: (display) => display.classList.add('heirgapr-hidden')
      },
      'date': {
        isEmpty: () => {
          // Try hardcoded IDs first, then dynamic
          const yearInput = document.querySelector('#heirgapr-year-edit') || document.querySelector('[id^="heirgapr-date"][type="number"]');
          const dateInput = document.querySelector('#heirgapr-date-edit') || document.querySelector('[id^="heirgapr-date"][type="date"]');
          const full = dateInput?.value;
          const year = yearInput?.value;
          return !full && !year;
        },
        hide: () => {
          // Try hardcoded IDs first, then dynamic
          const dateYearSection = document.getElementById('heirgapr-date-year-section') || document.querySelector('[id^="heirgapr-date-year-section"]');
          const dateFullSection = document.getElementById('heirgapr-date-full-section') || document.querySelector('[id^="heirgapr-date-full-section"]');
          const dateHelperFull = document.getElementById('heirgapr-date-helper-full');
          const dateHelperYear = document.getElementById('heirgapr-date-helper-year');
          if (dateYearSection?.parentElement) dateYearSection.parentElement.classList.add('heirgapr-hidden');
          if (dateFullSection) dateFullSection.classList.add('heirgapr-hidden');
          if (dateHelperFull) dateHelperFull.classList.add('heirgapr-hidden');
          if (dateHelperYear) dateHelperYear.classList.add('heirgapr-hidden');
          (document.getElementById('heirgapr-date-edit') || document.querySelector('[id^="heirgapr-date"][type="date"]'))?.classList.add('heirgapr-hidden');
          (document.getElementById('heirgapr-year-edit') || document.querySelector('[id^="heirgapr-date"][type="number"]'))?.classList.add('heirgapr-hidden');
          if (dateYearSection) dateYearSection.classList.add('heirgapr-hidden');
          if (dateFullSection) dateFullSection.classList.add('heirgapr-hidden');
        },
        getValue: () => {
          // Try hardcoded IDs first, then dynamic
          const yearInput = document.querySelector('#heirgapr-year-edit') || document.querySelector('[id^="heirgapr-date"][type="number"]');
          const dateInput = document.querySelector('#heirgapr-date-edit') || document.querySelector('[id^="heirgapr-date"][type="date"]');
          const full = dateInput?.value;
          const year = yearInput?.value;
          return full || year || '';
        },
        createDisplay: (value) => {
          let display = document.getElementById('heirgapr-date-display');
          if (display) display.remove();
          display = document.createElement('div');
          display.id = 'heirgapr-date-display';
          display.className = 'heirgapr-field-display';
          return display;
        },
        setDisplay: (display, value) => {
          display.textContent = value || '—';
          const dateField = document.getElementById('heirgapr-field-date');
          if (dateField) {
            const label = dateField.querySelector('label');
            if (label?.nextSibling) {
              label.parentNode.insertBefore(display, label.nextSibling.nextSibling);
            } else {
              dateField.appendChild(display);
            }
          }
          display.classList.remove('heirgapr-hidden');
        },
        hideDisplay: (display) => display.classList.add('heirgapr-hidden')
      },
      'location': {
        isEmpty: () => !document.getElementById('heirgapr-loc-edit')?.value,
        hide: () => document.getElementById('heirgapr-loc-edit')?.classList.add('heirgapr-hidden'),
        getValue: () => document.getElementById('heirgapr-loc-edit')?.value || '',
        createDisplay: (value) => {
          let display = document.getElementById('heirgapr-location-display');
          if (!display) {
            display = document.createElement('div');
            display.id = 'heirgapr-location-display';
            display.className = 'heirgapr-field-static';
            document.getElementById('heirgapr-loc-edit')?.parentElement?.appendChild(display);
          }
          return display;
        },
        setDisplay: (display, value) => {
          display.textContent = value || '—';
          display.classList.remove('heirgapr-hidden');
        },
        hideDisplay: (display) => display.classList.add('heirgapr-hidden')
      },
      'certainty': {
        isEmpty: () => !document.getElementById('heirgapr-cert')?.value,
        hide: () => document.getElementById('heirgapr-cert')?.classList.add('heirgapr-hidden'),
        getValue: () => document.getElementById('heirgapr-cert')?.value || '',
        createDisplay: () => null,
        setDisplay: () => {},
        hideDisplay: () => {}
      },
      'albums': {
        isEmpty: () => {
          const input = document.getElementById('heirgapr-albums-edit');
          return !input || !input.value || input.value.trim().length === 0;
        },
        hide: () => document.querySelector('.heirgapr-album-tag-wrapper')?.classList.add('heirgapr-hidden'),
        getValue: () => {
          const input = document.getElementById('heirgapr-albums-edit');
          return input && input.value ? input.value : '';
        },
        createDisplay: (value) => {
          let display = document.getElementById('heirgapr-albums-display');
          if (!display) {
            display = document.createElement('div');
            display.id = 'heirgapr-albums-display';
            display.className = 'heirgapr-field-display';
            document.querySelector('.heirgapr-album-tag-wrapper')?.parentElement?.appendChild(display);
          }
          return display;
        },
        setDisplay: (display, value) => {
          display.textContent = value || '—';
          display.classList.remove('heirgapr-hidden');
        },
        hideDisplay: (display) => display.classList.add('heirgapr-hidden')
      },
      'people': {
        isEmpty: () => {
          const input = document.getElementById('heirgapr-people-edit');
          return !input || !input.value || input.value.trim().length === 0;
        },
        hide: () => document.querySelector('.heirgapr-people-tag-wrapper')?.classList.add('heirgapr-hidden'),
        getValue: () => {
          const input = document.getElementById('heirgapr-people-edit');
          return input && input.value ? input.value : '';
        },
        createDisplay: (value) => {
          let display = document.getElementById('heirgapr-people-display');
          if (!display) {
            display = document.createElement('div');
            display.id = 'heirgapr-people-display';
            display.className = 'heirgapr-field-display';
            document.querySelector('.heirgapr-people-tag-wrapper')?.parentElement?.appendChild(display);
          }
          return display;
        },
        setDisplay: (display, value) => {
          display.textContent = value || '—';
          display.classList.remove('heirgapr-hidden');
        },
        hideDisplay: (display) => display.classList.add('heirgapr-hidden')
      }
    };
    
    // Process each standard field from config
    const standardFields = window.STANDARD_FIELDS_CONFIG || {};
    const visibility = window.STANDARD_FIELDS_VISIBILITY || {};
    
    Object.entries(standardFields).forEach(([fieldKey, fieldConfig]) => {
      // Skip if field is not marked visible
      if (visibility[fieldKey] === false) {
        return;
      }
      
      // Get field container
      const containerId = fieldMap[fieldKey];
      const fieldContainer = containerId ? document.getElementById(containerId) : null;
      if (!fieldContainer) return;
      
      // Get handler for this field type
      const handler = fieldTypeHandlers[fieldKey] || fieldTypeHandlers[fieldConfig.type];
      if (!handler) {

        return;
      }
      
      // Hide inputs
      handler.hide();
      
      // Check if field is empty
      const isEmpty = handler.isEmpty();
      
      // Determine if field should be hidden (setting='hide' && isEmpty)
      const shouldHide = isEmpty && shouldHideEmptyFieldInReadOnly(fieldContainer, isEmpty);
      
      if (shouldHide) {
        // Hide entire field container AND its labels
        fieldContainer.classList.add('heirgapr-hidden');
        // Explicitly hide any labels inside to avoid floating labels
        const labels = fieldContainer.querySelectorAll('label');
        labels.forEach(label => label.classList.add('heirgapr-hidden'));
      } else {
        // Show read-only display value
        const value = handler.getValue();
        const display = handler.createDisplay(value);
        if (display) {
          handler.setDisplay(display, value);
        }
      }
    });
    
    // === Hide help text in trash mode (read-only) ===
    const helpTexts = document.querySelectorAll('.heirgapr-help-text');
    helpTexts.forEach(el => el.classList.add('heirgapr-hidden'));
    
    // === Handle action buttons based on mode ===
    const saveBtn = document.getElementById('heirgapr-save');
    const deleteBtn = document.getElementById('heirgapr-delete');
    const downloadBtn = document.getElementById('heirgapr-download');
    const rotateBtn = document.getElementById('heirgapr-rotate');
    const formActionsRow = document.querySelector('.heirgapr-actions');
    
    // Only hide and replace buttons if in trash mode
    if (mode === 'trash') {
      // Hide normal action buttons without destroying them
      [saveBtn, deleteBtn, downloadBtn, rotateBtn].forEach(el => {
        if (el) el.classList.add('heirgapr-hidden');
      });
      
      // Create trash action buttons
      const recoveryEnabled = window.HEIRLOOM_LIMITS?.enableImageRecovery ?? true;

      
      if (formActionsRow && !document.getElementById('heirgapr-trash-actions') && recoveryEnabled) {

        const trashActionsDiv = document.createElement('div');
        trashActionsDiv.id = 'heirgapr-trash-actions';
        trashActionsDiv.className = 'heirgapr-trash-actions';
        
        const restoreBtn = document.createElement('button');
        restoreBtn.type = 'button';
        restoreBtn.className = 'btn btn-primary btn-sm';
        restoreBtn.id = 'heirgapr-trash-restore';
        restoreBtn.textContent = 'Restore';
        restoreBtn.addEventListener('click', restoreImage);
        
        const permanentDeleteBtn = document.createElement('button');
        permanentDeleteBtn.type = 'button';
        permanentDeleteBtn.className = 'btn btn-danger btn-sm';
        permanentDeleteBtn.id = 'heirgapr-trash-delete';
        permanentDeleteBtn.textContent = 'Permanently Delete';
        permanentDeleteBtn.addEventListener('click', permanentlyDeleteImage);
        
        trashActionsDiv.appendChild(restoreBtn);
        trashActionsDiv.appendChild(permanentDeleteBtn);
        
        // Append trash buttons (don't clear the container - just add to it)
        formActionsRow.appendChild(trashActionsDiv);
      } else {

      }
    } else {
      // Show normal action buttons when NOT in trash mode
      [saveBtn, deleteBtn, downloadBtn, rotateBtn].forEach(el => {
        if (el) el.classList.remove('heirgapr-hidden');
      });
      
      // Remove trash action buttons when exiting trash mode
      const trashActions = document.getElementById('heirgapr-trash-actions');
      if (trashActions) {
        trashActions.remove();
      }
    }
    
    // === Lock custom metadata fields ===
    if (cachedCustomFields && cachedCustomFields.length > 0) {

      cachedCustomFields.forEach(field => {
        const input = document.getElementById(`heirgapr-custom-${field.slug}`);
        const fieldWrapper = input?.closest('.heirgapr-field');
        if (input && fieldWrapper) {
          // Check if field is empty and determine display value
          let isEmpty = false;
          let displayValue = '—';
          
          if (field.type === 'dropdown') {
            const selectedValue = input.value;
            isEmpty = selectedValue === '' || selectedValue === null || selectedValue === undefined;
            if (!isEmpty) {
              const selectedOption = Array.from(input.options).find(opt => opt.value === selectedValue);
              displayValue = selectedOption ? selectedOption.textContent : selectedValue;
            }
          } else {
            isEmpty = !input.value;
            displayValue = input.value || '—';
          }
          
          // Apply empty field display setting
          if (isEmpty && shouldHideEmptyFieldInReadOnly(fieldWrapper, true)) {
            // Hide the entire field when empty and setting is 'hide'

            input.classList.add('heirgapr-hidden');
            const existingDisplay = document.getElementById(`heirgapr-custom-display-${field.slug}`);
            if (existingDisplay) existingDisplay.remove();
          } else {
            // Show field with display value

            input.classList.add('heirgapr-hidden');
            
            let display = document.getElementById(`heirgapr-custom-display-${field.slug}`);
            if (!display) {
              display = document.createElement('div');
              display.id = `heirgapr-custom-display-${field.slug}`;
              display.className = field.type === 'textarea' ? 'heirgapr-field-static' : 'heirgapr-field-display';

              input.parentElement.insertBefore(display, input);
            } else {

            }
            
            display.textContent = displayValue;
            if (field.type === 'textarea') {
              display.style.whiteSpace = 'pre-wrap';
            }
            display.classList.remove('heirgapr-hidden');

          }
        }
      });

    }
    
    // Engagement rendering happens in openModal() after all data is loaded, not here
  }
  
  // --- Engagement Upsell: Show when addon not installed/active ---
  function renderEngagementUpsellCore(container) {
    const upsellBox = document.createElement('div');
    upsellBox.style.cssText = `
      position: absolute;
      bottom: 10px;
      left: 10px;
      background: #000;
      color: #ffffff;
      padding: 10px;
      border-radius: 4px;
      font-size: 12px;
      max-width: 200px;
      line-height: 1.4;
    `;
    
    const isAdmin = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard && heirgaprDashboard.isAdmin) ? true : false;
    
    if (isAdmin) {
      upsellBox.style.cursor = 'pointer';
      upsellBox.innerHTML = `<strong>♡ Likes · 💬 Comments</strong><br><small>Enable with Engagement Add-On</small>`;
      upsellBox.addEventListener('click', () => {
        // Open Freemius checkout for engagement addon
        const upgradeUrl = (heirgaprDashboard && heirgaprDashboard.upgradeUrl) || window.HEIRLOOM_PRO_URL || '#';
        window.open(upgradeUrl, '_blank');
      });
      upsellBox.addEventListener('mouseenter', () => {
        upsellBox.style.background = '#1a1a1a';
      });
      upsellBox.addEventListener('mouseleave', () => {
        upsellBox.style.background = '#000';
      });
    } else {
      upsellBox.innerHTML = `♡ Like · 💬 Comment<br><small>Feature not available</small>`;
    }
    
    container.appendChild(upsellBox);
  }
  
  // --- Engagement Section: Core creates empty container, add-on handles rendering ---
  function renderEngagementSection(imageId, isDeleted, mode) {
    // Check if engagement add-on is active
    if (!window.heirgapr_ENGAGEMENT_ADDON?.active) {
      // Addon not installed - show upsell
      const container = document.createElement('div');
      container.id = 'heirgapr-engagement-container';
      
      const modalImg = document.getElementById('heirgapr-modal-img');
      const modalImgContainer = modalImg?.parentElement;
      if (modalImgContainer) {
        modalImgContainer.style.position = 'relative';
        
        // IMPORTANT: Remove any old engagement container before adding new one
        // Prevents accumulation when user navigates between images
        const oldContainer = modalImgContainer.querySelector('#heirgapr-engagement-container');
        if (oldContainer) {
          oldContainer.remove();
        }
        
        renderEngagementUpsellCore(container);
        modalImgContainer.appendChild(container);
      }
      return;
    }
    
    if (mode === 'trash') {
      return;
    }
    
    // Core just creates the empty container structure
    // The add-on's JS will populate it with markup and handle all logic
    const container = document.createElement('div');
    container.id = 'heirgapr-engagement-container';
    
    // Get modal image element and position container
    const modalImg = document.getElementById('heirgapr-modal-img');
    const modalImgContainer = modalImg?.parentElement;
    if (modalImgContainer) {
      modalImgContainer.style.position = 'relative';
      
      // IMPORTANT: Remove any old engagement container before adding new one
      // This prevents stale badge IDs from accumulating in the DOM
      const oldContainer = modalImgContainer.querySelector('#heirgapr-engagement-container');
      if (oldContainer) {
        oldContainer.remove();
      }
      
      modalImgContainer.appendChild(container);
    }
    
    // Create placeholder for expanded comments section (add-on will populate)
    const expandedSection = document.createElement('div');
    expandedSection.id = 'heirgapr-engagement-expanded';
    expandedSection.className = 'heirgapr-engagement-expanded heirgapr-hidden';
    
    const modalMeta = document.getElementById('heirgapr-modal-meta');
    if (modalMeta) {
      // IMPORTANT: Remove any old expanded section before adding new one
      const oldExpanded = modalMeta.querySelector('#heirgapr-engagement-expanded');
      if (oldExpanded) {
        oldExpanded.remove();
      }
      
      modalMeta.insertBefore(expandedSection, modalMeta.firstChild);
    }
    
    // Dispatch event so add-on knows to render engagement UI
    // Pass core functions through event detail for clean dependency injection
    const event = new CustomEvent('heirgapr-modal-engagement-ready', {
      detail: {
        imageId,
        container,
        expandedSection,
        modalMeta,
        // Core functions for engagement to use
        handlers: {
          onLike: handleLikeClick,
          onLoadEngagement: loadEngagementData,
          userHasCapability: userHasCapability
        }
      }
    });
    document.dispatchEvent(event);
  }
  // --- Toggle inline expanded comments section - hides/shows metadata ---
  function toggleCommentsExpanded(imageId, expandedSection) {
    const isHidden = expandedSection.classList.contains('heirgapr-hidden');
    
    if (isHidden) {
      // Show comments and hide all other metadata fields
      expandedSection.classList.remove('heirgapr-hidden');
      
      // Use CSS class instead of inline styles
      if (modalMeta) {
        modalMeta.classList.add('heirgapr-engagement-active');
      }
      
      // Load comments data
      const commentThread = expandedSection.querySelector('#heirgapr-comments-thread');
      loadCommentsData(imageId, commentThread);
      
      // Setup comment submission
      const commentInput = expandedSection.querySelector('#heirgapr-comment-input');
      const commentSubmit = expandedSection.querySelector('#heirgapr-comment-submit');
      
      if (commentSubmit) {
        // Remove old handlers
        const newSubmit = commentSubmit.cloneNode(true);
        commentSubmit.parentNode.replaceChild(newSubmit, commentSubmit);
        
        // Add new handlers
        newSubmit.addEventListener('click', (e) => {
          e.preventDefault();
          const newInput = expandedSection.querySelector('#heirgapr-comment-input');
          const newThread = expandedSection.querySelector('#heirgapr-comments-thread');
          handleCommentSubmit(imageId, newInput, newThread, expandedSection);
        });
      }
      
      if (commentInput) {
        // Remove old handlers
        const newInput = commentInput.cloneNode(true);
        commentInput.parentNode.replaceChild(newInput, commentInput);
        
        // Add new handlers
        newInput.addEventListener('keypress', (e) => {
          if (e.key === 'Enter' && !e.shiftKey) {
            e.preventDefault();
            const thread = expandedSection.querySelector('#heirgapr-comments-thread');
            handleCommentSubmit(imageId, newInput, thread, expandedSection);
          }
        });
        
        newInput.focus();
      }
    } else {
      // Hide comments and show all metadata fields again
      expandedSection.classList.add('heirgapr-hidden');
      
      // Remove CSS class
      if (modalMeta) {
        modalMeta.classList.remove('heirgapr-engagement-active');
      }
    }
  }

  
  // --- Load engagement data (likes, comments) ---
  function loadEngagementData(imageId, container) {
    // Load likes
    ajax('heirgapr_get_likes', { image_id: imageId })
      .then(res => {
        if (!res.success) return;
        
        const likeCount = res.data?.like_count || 0;
        const userHasLiked = res.data?.user_has_liked || false;
        
        const likeBadge = document.querySelector(`#heirgapr-like-count-${imageId}`);
        if (likeBadge) likeBadge.textContent = likeCount;
        
        const likeIcon = container.querySelector('#heirgapr-like-icon');
        if (likeIcon) {
          if (userHasLiked) {
            likeIcon.classList.add('is-liked');
          } else {
            likeIcon.classList.remove('is-liked');
          }
        }
      })
      .catch(err => {
          // Silently handle error
        });
    
    // Load comments count
    ajax('heirgapr_get_comments', { image_id: imageId })
      .then(res => {
        if (!res.success) {
          // Handle error silently
        }
        
        const comments = res.data?.comments || [];
        const commentBadge = document.querySelector(`#heirgapr-comment-count-${imageId}`);
        

        if (commentBadge) commentBadge.textContent = comments.length;
      })
      .catch(err => {
          // Silently handle AJAX error
        });
  }
  

  
  // --- Handle like button click ---
  function handleLikeClick(imageId, likeIcon, container) {
    if (!isUserLogged()) {
      showAuthModal('You must be logged in to like photos.');
      return;
    }
    
    const isLiked = likeIcon.classList.contains('is-liked');
    const action = isLiked ? 'heirgapr_unlike_image' : 'heirgapr_like_image';
    
    ajax(action, { image_id: imageId })
      .then(res => {
        if (!res.success) {
          showToast(res.data?.message || 'Error updating like', 'error');
          return;
        }
        
        const likeCount = res.data?.like_count || 0;
        const likeBadge = document.querySelector(`#heirgapr-like-count-${imageId}`);
        
        if (isLiked) {
          likeIcon.classList.remove('is-liked');
        } else {
          likeIcon.classList.add('is-liked');
        }
        
        if (likeBadge) likeBadge.textContent = likeCount;
        
          showToast(heirgaprDashboard.i18n.likeRemoved, 'success');
      })
      .catch(err => {

        showToast('Error updating like', 'error');
      });
  }

  // --- Helper: Check if user is logged in ---
  function isUserLogged() {
    return !!heirgaprDashboard?.userCapabilities;
  }







  // --- Restore a soft-deleted image ---
  function restoreImage() {
    if (!activeId) return;
    
    // Safety check: recovery must be enabled
    const recoveryEnabled = window.HEIRLOOM_LIMITS?.enableImageRecovery ?? true;
    if (!recoveryEnabled) {
      showErrorModal('Image recovery is not enabled');
      return;
    }
    
    // Show restore confirmation (no duplicate check - duplicates allowed)
    showConfirmModal(
      'Restore Image?',
      'This will restore the image back to your gallery.',
      () => {
        proceedWithRestore();
      },
      'Restore',
      'Cancel',
      'btn-primary'
    );
    
    // Helper to perform the actual restore after user confirms
    function proceedWithRestore() {
      ajax('heirgapr_restore_image', { id: activeId }).then(res => {
        if (handleAjaxError(res)) return;
        
        if (res.success) {
          showToast(heirgaprDashboard.i18n.imageRestored, 'success');
          closeModal();
          
          // Refresh trash view
          ajax('heirgapr_get_deleted_count').then(res => {
            if (res.success) {
              deletedImageCount = res.data.deleted_count || 0;
              document.getElementById('heirgapr-deleted-count-text').textContent = `Trash (${deletedImageCount})`;
            }
          });
          // Reload trash view and ensure counter updates
          load(true).then(() => {
            updateImageCounter();
          });
        } else {
          showToast(heirgaprDashboard.i18n.failedToRestore, 'error');
        }
      });
    }
  }
  
  /**
   * Load and render custom metadata fields in the modal
   * Loads and populates custom metadata fields
   * Trigger hook for add-ons to render custom metadata fields
   * Returns a promise that resolves when rendering is complete
   */
  function loadAndRenderCustomMetadataFields(imageId) {

    return new Promise((resolve, reject) => {
      // Trigger hook for add-on to render custom fields
      if (window.heirgapr && window.heirgapr.hooks) {
        window.heirgapr.hooks.doAction('heirgapr_modal_opened', { imageId: imageId });
      }
      
      // Give add-on a moment to render, then do core cleanup
      setTimeout(() => {
        // Re-apply lock if in a locked mode
        if (currentLockMode) {
          lockModalForReadOnlyMode(currentLockMode);
        }
        
        // --- Focus the first visible input field in the modal (after all fields populated) ---
        const firstInput = modal.querySelector('input, textarea, select');
        if (firstInput && typeof firstInput.focus === 'function') {
          firstInput.focus();
        }
        
        resolve();
      }, 100);
    });
  }
  
  /**
   * Clear custom fields containers if add-on is not active
   */
  // === CUSTOM FIELDS: Delegated to add-on via hooks ===
  // The following functions are now handled by the custom fields add-on:
  // - clearCustomFieldsIfNotActive()
  // - ensureCustomFieldsRendered()  
  // - preRenderCustomFieldInput()
  // - populateCustomFieldValues()
  // 
  // Core triggers 'heirgapr_page_loaded' and 'heirgapr_modal_opened' hooks
  // Add-on listens and performs custom field rendering

  
  // --- Permanently delete a soft-deleted image ---
  function permanentlyDeleteImage() {
    if (!activeId) return;
    
    showConfirmModal(
      'Permanently Delete?',
      'This will permanently delete the image and cannot be undone.',
      () => {
        ajax('heirgapr_permanently_delete_image', { id: activeId }).then(res => {
          if (handleAjaxError(res)) return;
          
          if (res.success) {
            showToast(heirgaprDashboard.i18n.imagePermanentlyDeleted, 'success');
            closeModal();
            // Refresh trash view
            ajax('heirgapr_get_deleted_count').then(res => {
              if (res.success) {
                deletedImageCount = res.data.deleted_count || 0;
                document.getElementById('heirgapr-deleted-count-text').textContent = `Trash (${deletedImageCount})`;
              }
            });
            load(true); // Reload trash view
          } else {
            showToast(heirgaprDashboard.i18n.failedToDeleteImage, 'error');
          }
        });
      },
      'Delete Permanently',
      'Cancel'
    );
  }
  
  function attachFormChangeListeners() {

    
    // Instead of looking for hardcoded IDs, find ALL rendered edit fields and attach listeners
    const editFields = document.querySelectorAll('.heirgapr-field-edit');
    
    editFields.forEach(fieldDiv => {
      // Get all inputs, textareas, and selects within this field
      const inputs = fieldDiv.querySelectorAll('input, textarea, select');
      
      inputs.forEach(input => {
        if (input) {
          input.addEventListener('input', () => {
            hasUnsavedChanges = hasFormChanged();
          });
          input.addEventListener('change', () => {
            hasUnsavedChanges = hasFormChanged();
          });
        }
      });
    });
    

  }

  // Expose global function for add-ons to trigger unsaved changes detection
  window.checkForUnsavedChanges = function() {
    hasUnsavedChanges = hasFormChanged();
  };

  // Expose global function for add-ons to recapture initial state after save
  window.recaptureAddonInitialState = function() {
    // This allows add-ons like custom fields to recapture their initial state
    // after the form has been saved
  };

  // --- Close modal (fix focus issue for accessibility) ---
  function closeModal() {
    // In trash mode, skip unsaved changes check (nothing can be edited anyway)
    if (isSoftDeleted) {
      currentImageStale = false;  // Reset staleness flag
      resetModalForClose();
      return;
    }

    // If the currently open image has been deleted (detected by backend), skip unsaved changes check
    // Unsaved changes are moot if the image is gone
    if (currentImageDeleted) {
      resetModalForClose();
      return;
    }

    // If the currently open image no longer exists (deleted elsewhere), skip unsaved changes check
    // Unsaved changes are moot if the image is gone
    if (activeId && !itemsById.has(String(activeId))) {
      resetModalForClose();
      return;
    }
    
    // Check for unsaved changes (either flag set OR form values changed)
    // Only show dialog if user is in edit mode
    const modalMeta = document.getElementById('heirgapr-modal-meta');
    const isEditMode = modalMeta?.classList.contains('heirgapr-modal-state-edit');
    const hasChanges = hasUnsavedChanges || hasFormChanged();
    

    
    if (hasChanges && isEditMode) {

      // Validate with server that image still exists before prompting
      // If it's been deleted, no point asking about unsaved changes
      ajax('heirgapr_validate_image', { id: activeId })
        .then(res => {
          if (res.success && res.data?.exists) {
            // Image still exists, show unsaved changes dialog
            showUnsavedChangesDialog(() => {
              resetModalForClose();
            });
          } else {
            // Image no longer exists, close silently
            currentImageDeleted = true;
            resetModalForClose();
          }
        })
        .catch(() => {
          // Validation call failed, assume image still exists
          showUnsavedChangesDialog(() => {
            resetModalForClose();
          });
        });
      return;
    }
    resetModalForClose();
  }
  
  function resetModalForClose() {
    if (document.activeElement && modal && modal.contains(document.activeElement)) {
      document.activeElement.blur();
      if (document.body) document.body.focus();
    }

    if (modal) {
      modal.classList.remove('show');
      if ('inert' in modal) {
        modal.inert = true;
      }
      modal.removeAttribute('aria-hidden');
      // CRITICAL: Force pointer-events off immediately
      modal.style.pointerEvents = 'none';
      modal.style.zIndex = '-1';
    }
    
    // Remove engagement-expanded element when closing modal
    const engagementExpanded = document.getElementById('heirgapr-engagement-expanded');
    if (engagementExpanded) {
      engagementExpanded.remove();
    }
    
    if (modalImg) modalImg.src = '';
    activeId = null;
    hasUnsavedChanges = false;
    
    // Clear custom fields cache so they're fetched fresh if default values changed
    cachedCustomFields = null;
    customFieldsRendered = false;
    
    // CRITICAL FIX: Ensure grid is clickable again
    if (grid) {
      grid.style.pointerEvents = 'auto';
      grid.style.zIndex = 'auto';
    }
    
    // Remove modal from DOM immediately (don't wait 200ms)
    // Don't remove from DOM - just hide it so it can be reopened
    // If we remove it, the next openModal() call will fail because modal is detached
    modal.style.display = 'none';

  }

  // === FULLSCREEN IMAGE PREVIEW ===
  let fullscreenPreview = null;
  let isFullscreenActive = false;

  function createFullscreenPreview() {
    if (fullscreenPreview) return fullscreenPreview;
    
    const preview = document.createElement('div');
    preview.className = 'heirgapr-fullscreen-preview';
    preview.innerHTML = `
      <div class="heirgapr-fullscreen-preview-container">
        <img class="heirgapr-fullscreen-preview-image" alt="Fullscreen preview" />
        <button class="heirgapr-fullscreen-close" type="button" title="Close (ESC)">✕</button>
        <button class="heirgapr-fullscreen-nav heirgapr-fullscreen-nav-prev" type="button" title="Previous (←)">‹</button>
        <button class="heirgapr-fullscreen-nav heirgapr-fullscreen-nav-next" type="button" title="Next (→)">›</button>
        <div class="heirgapr-fullscreen-info"></div>
      </div>
    `;
    
    document.body.appendChild(preview);
    
    // Event listeners
    const closeBtn = preview.querySelector('.heirgapr-fullscreen-close');
    const prevBtn = preview.querySelector('.heirgapr-fullscreen-nav-prev');
    const nextBtn = preview.querySelector('.heirgapr-fullscreen-nav-next');
    
    closeBtn.addEventListener('click', closeFullscreenPreview);
    prevBtn.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      // Block if button is disabled or any loading is in progress (same safeguards as regular nav)
      if (!prevBtn.disabled && !isLoadingModalData && !isImageLoading) {
        navigateFullscreenPreview('prev');
      }
    });
    nextBtn.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      // Block if button is disabled or any loading is in progress (same safeguards as regular nav)
      if (!nextBtn.disabled && !isLoadingModalData && !isImageLoading) {
        navigateFullscreenPreview('next');
      }
    });
    
    // Click on backdrop to close
    preview.addEventListener('click', (e) => {
      if (e.target === preview) {
        closeFullscreenPreview();
      }
    });
    
    return preview;
  }

  function enterFullscreenPreview() {
    if (!activeId || !modalImg || !modalImg.src) return;
    
    isFullscreenActive = true;
    fullscreenPreview = createFullscreenPreview();
    
    const ids = getCurrentImageIds();
    const index = ids.indexOf(String(activeId));
    const item = itemsById.get(String(activeId));
    
    // Update image and info
    const img = fullscreenPreview.querySelector('.heirgapr-fullscreen-preview-image');
    const info = fullscreenPreview.querySelector('.heirgapr-fullscreen-info');
    const prevBtn = fullscreenPreview.querySelector('.heirgapr-fullscreen-nav-prev');
    const nextBtn = fullscreenPreview.querySelector('.heirgapr-fullscreen-nav-next');
    
    img.src = item?.full || item?.thumb || modalImg.src;
    img.alt = item?.title || `Photo ${activeId}`;
    // Use totalImageCount (from API) for accurate filtered count, but current position in loaded set
    info.textContent = `${index} of ${totalImageCount}`;
    
    // Update button states - disable if no more items in current loaded set
    prevBtn.disabled = index <= 0;
    nextBtn.disabled = index >= ids.length - 1;
    
    // Hide the edit modal before showing fullscreen (use class, not inline style, so it can be restored)
    if (modal) {
      modal.classList.remove('show');
      if ('inert' in modal) {
        modal.inert = true;
      }
    }
    
    // Show preview with fade-in
    fullscreenPreview.classList.add('heirgapr-active');
    
    // Add keyboard handler
    document.addEventListener('keydown', handleFullscreenKeydown);
  }

  function closeFullscreenPreview() {
    if (!fullscreenPreview) return;
    
    isFullscreenActive = false;
    fullscreenPreview.classList.remove('heirgapr-active');
    
    // Remove keyboard handler
    document.removeEventListener('keydown', handleFullscreenKeydown);
    
    // Clean up preview element after transition
    setTimeout(() => {
      if (fullscreenPreview && fullscreenPreview.parentElement) {
        fullscreenPreview.remove();
        fullscreenPreview = null;
      }
      
      // Reopen the modal with the current image
      if (activeId && modal && itemsById.has(String(activeId))) {
        modal.classList.add('show');
        if ('inert' in modal) {
          modal.inert = false;
        }
      }
    }, 200);
  }

  function navigateFullscreenPreview(direction) {
    if (!isFullscreenActive || !activeId) return;
    
    // GUARD: Prevent navigation while modal data or image is loading
    if (isLoadingModalData || isImageLoading) {
      return;
    }
    
    // DEBOUNCE: Prevent rapid repeated navigation calls (min 500ms between attempts)
    // This is the same safeguard used in navigateModal() to prevent cascading errors
    const now = Date.now();
    if (now - lastNavigationTime < 500) {
      return;
    }
    lastNavigationTime = now;
    
    const ids = getCurrentImageIds();
    const index = ids.indexOf(String(activeId));
    
    if (direction === 'prev' && index > 0) {
      openModal(ids[index - 1]);
      updateFullscreenPreview();
    } else if (direction === 'next' && index < ids.length - 1) {
      openModal(ids[index + 1]);
      updateFullscreenPreview();
    }
  }

  function updateFullscreenPreview() {
    if (!fullscreenPreview || !isFullscreenActive) return;
    
    const ids = getCurrentImageIds();
    const index = ids.indexOf(String(activeId));
    const item = itemsById.get(String(activeId));
    
    const img = fullscreenPreview.querySelector('.heirgapr-fullscreen-preview-image');
    const info = fullscreenPreview.querySelector('.heirgapr-fullscreen-info');
    const prevBtn = fullscreenPreview.querySelector('.heirgapr-fullscreen-nav-prev');
    const nextBtn = fullscreenPreview.querySelector('.heirgapr-fullscreen-nav-next');
    
    img.src = item?.full || item?.thumb;
    img.alt = item?.title || `Photo ${activeId}`;
    // Use totalImageCount (from API) for accurate filtered count, but current position in loaded set
    info.textContent = `${index} of ${totalImageCount}`;
    
    prevBtn.disabled = index <= 0;
    nextBtn.disabled = index >= ids.length - 1;
  }

  function handleFullscreenKeydown(e) {
    if (!isFullscreenActive) return;
    
    // Only handle arrow keys and escape in fullscreen
    if (e.key !== 'Escape' && e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') {
      return;
    }
    
    // CRITICAL: Stop event from propagating to regular modal handler
    e.preventDefault();
    e.stopPropagation();
    
    // Block keyboard navigation if any loading is in progress
    if (isLoadingModalData || isImageLoading) return;
    
    if (e.key === 'Escape') {
      closeFullscreenPreview();
    } else if (e.key === 'ArrowLeft') {
      navigateFullscreenPreview('prev');
    } else if (e.key === 'ArrowRight') {
      navigateFullscreenPreview('next');
    }
  }

  // Modal close and navigation event listeners
  if (modalClose) {
    modalClose.onclick = closeModal;
  }

  // Add click handler to modal image for fullscreen preview
  if (modalImg) {
    modalImg.addEventListener('click', (e) => {
      e.stopPropagation();
      if (!isFullscreenActive) {
        enterFullscreenPreview();
      }
    });
  }
  
  // --- Add title link click handler ---
  const titleLink = document.getElementById('heirgapr-add-title-link');
  const titleInput = document.getElementById('heirgapr-modal-title');
  const titleLabel = document.getElementById('heirgapr-modal-title-label');
  if (titleLink && titleInput && titleLabel) {
    titleLink.addEventListener('click', (e) => {
      e.preventDefault();
      titleLink.classList.add('heirgapr-hidden');
      titleInput.classList.remove('heirgapr-hidden');
      titleLabel.classList.remove('heirgapr-hidden');
      titleInput.focus();
    });
  }

  // --- Add date mode tab handlers ---
  const dateTabYear = document.getElementById('heirgapr-date-tab-year') || document.querySelector('[id^="heirgapr-date-tab-year"]');
  const dateTabFull = document.getElementById('heirgapr-date-tab-full') || document.querySelector('[id^="heirgapr-date-tab-full"]');
  const dateYearSection = document.getElementById('heirgapr-date-year-section') || document.querySelector('[id^="heirgapr-date-year-section"]');
  const dateFullSection = document.getElementById('heirgapr-date-full-section') || document.querySelector('[id^="heirgapr-date-full-section"]');
  const dateInput = document.getElementById('heirgapr-date-edit') || document.querySelector('[id^="heirgapr-date"][type="date"]');
  const yearInput = document.getElementById('heirgapr-year-edit') || document.querySelector('[id^="heirgapr-date"][type="number"]');
  
  function setDateMode(mode) {
    if (dateYearSection && dateFullSection) {
      if (mode === 'year') {
        // Switch to year mode
        dateYearSection.classList.add('heirgapr-visible');
        dateFullSection.classList.remove('heirgapr-visible');
        if (dateTabYear) dateTabYear.classList.add('heirgapr-date-tab-active');
        if (dateTabFull) dateTabFull.classList.remove('heirgapr-date-tab-active');
        // Don't set focus here - let the smart focus code handle it at the end of modal load
      } else if (mode === 'full') {
        // Switch to full date mode
        dateYearSection.classList.remove('heirgapr-visible');
        dateFullSection.classList.add('heirgapr-visible');
        if (dateTabFull) dateTabFull.classList.add('heirgapr-date-tab-active');
        if (dateTabYear) dateTabYear.classList.remove('heirgapr-date-tab-active');
        // Don't set focus here - let the smart focus code handle it at the end of modal load
      }
    }
    // Note: Don't set hasUnsavedChanges here - let input value changes (via listeners) determine it
  }
  
  if (dateTabYear) {
    dateTabYear.addEventListener('click', (e) => {
      e.preventDefault();
      setDateMode('year');
    });
  }
  
  if (dateTabFull) {
    dateTabFull.addEventListener('click', (e) => {
      e.preventDefault();
      setDateMode('full');
    });
  }
  
  // --- Sync year value when date input changes ---
  if (dateInput && yearInput) {
    dateInput.addEventListener('change', (e) => {
      if (dateInput.value) {
        // Extract year from YYYY-MM-DD format
        const parts = dateInput.value.split('-');
        const yearFromDate = parts[0];
        if (yearFromDate) {
          yearInput.value = yearFromDate;
        }
      }
      // Track unsaved changes
      hasUnsavedChanges = hasFormChanged();
    });
  }
  
  // Track changes to year field (and clear stale full date)
  if (yearInput) {
    const clearFullDate = () => {
      if (dateInput) {
        dateInput.value = '';
      }
    };
    
    yearInput.addEventListener('change', (e) => {
      clearFullDate();
      hasUnsavedChanges = hasFormChanged();
    });
    yearInput.addEventListener('input', (e) => {
      clearFullDate();
      hasUnsavedChanges = hasFormChanged();
    });
  }
  
  // Prevent Enter key from triggering unexpected behavior on form inputs
  if (yearInput) {
    yearInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
      }
    });
  }
  if (dateInput) {
    dateInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
      }
    });
  }
  [document.getElementById('heirgapr-cap'), document.getElementById('heirgapr-loc-edit'), document.getElementById('heirgapr-cert'), document.getElementById('heirgapr-modal-title')].forEach(input => {
    if (input) {
      input.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && e.ctrlKey === false && e.metaKey === false) {
          e.preventDefault(); // Don't submit on plain Enter
        }
      });
    }
  });
  
  if (modal) {
    modal.addEventListener('mousedown', function(e) {
      if (e.target === modal) closeModal();
    });
  }

  // --- Modal close on backdrop click ---
  const modalBackdrop = document.querySelector('.heirgapr-modal-backdrop');
  if (modalBackdrop) {
    modalBackdrop.addEventListener('click', closeModal);
  }

  // --- Debug: log arrow button clicks and navigation ---
  if (modalPrev) {
    modalPrev.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      // Block if button is disabled or any loading is in progress
      if (!this.disabled && !isLoadingModalData && !isImageLoading) {
        navigateModal('prev');
      }
    });
  }
  if (modalNext) {
    modalNext.addEventListener('click', function(e) {
      e.preventDefault();
      e.stopPropagation();
      // Block if button is disabled or any loading is in progress
      if (!this.disabled && !isLoadingModalData && !isImageLoading) {
        navigateModal('next');
      }
    });
  }

  document.addEventListener('keydown', (e) => {
    // CRITICAL: If fullscreen is active, let fullscreen handler take over (skip this modal handler)
    if (isFullscreenActive) return;
    
    if (!modal || !modal.classList.contains('show')) return;
    if (e.key === 'Escape') closeModal();
    else if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
      // Block keyboard navigation if any loading is in progress
      if (isLoadingModalData || isImageLoading) return;
      
      // Don't navigate if a form input is focused (user needs arrows for text/select)
      const focusedElement = document.activeElement;
      const isFormElement = focusedElement && (
        focusedElement.tagName === 'INPUT' ||
        focusedElement.tagName === 'TEXTAREA' ||
        focusedElement.tagName === 'SELECT'
      );
      if (!isFormElement) {
        if (e.key === 'ArrowLeft') navigateModal('prev');
        else if (e.key === 'ArrowRight') navigateModal('next');
      }
    }
    // Don't prevent Enter in form inputs - let them handle their own behavior
  });

  // --- Rotate button handler ---
  const rotateBtn = document.getElementById('heirgapr-rotate');
  if (rotateBtn) {
    rotateBtn.addEventListener('click', () => {
      if (!activeId) return;
      rotateBtn.disabled = true;
      rotateBtn.textContent = '...';
      rotateBtn.style.transform = 'rotate(-90deg)';
      rotateBtn.style.transition = 'transform 0.3s ease-in-out';
      
      ajax('heirgapr_rotate_image', { id: activeId, expected_modified: currentImagePostModified }).then(res => {
        // Handle known conflict types BEFORE generic error handler
        // so staleness/deleted errors show proper UI instead of generic error
        
        // Handle staleness error (image modified since user opened modal)
        if (!res.success && res.data?.type === 'stale') {
          showConfirmModal(
            'Image Has Changed',
            'This image was modified (conflict detected). Please refresh the page to see the latest version before rotating.',
            () => {
              location.reload();
            },
            'Refresh Page',
            'Cancel'
          );
          rotateBtn.textContent = '↺';
          rotateBtn.style.transform = 'rotate(0deg)';
          rotateBtn.disabled = false;
          return;
        }

        // Handle deleted image
        if (!res.success && res.data?.type === 'deleted') {
          currentImageDeleted = true;  // Mark image as deleted
          showConfirmModal(
            'Image Has Been Deleted',
            'This image has been deleted. Please refresh the page to continue.',
            () => {
              location.reload();
            },
            'Refresh Page',
            'Cancel'
          );
          rotateBtn.textContent = '↺';
          rotateBtn.style.transform = 'rotate(0deg)';
          rotateBtn.disabled = false;
          return;
        }

        // Handle generic errors (auth, permissions, server errors, etc.)
        if (handleAjaxError(res)) {
          rotateBtn.textContent = '↺';
          rotateBtn.style.transform = 'rotate(0deg)';
          rotateBtn.disabled = false;
          return;
        }

        if (res.success) {
          // Update timestamp since image was modified (rotated)
          if (res.data?.post_modified) {
            currentImagePostModified = res.data.post_modified;
          }
          
          // Update modified info section if returned from server
          if (res.data?.modified_date_formatted && res.data?.modified_author) {
            const modifiedLine = document.getElementById('heirgapr-info-modified-line');
            if (modifiedLine) {
              modifiedLine.textContent = `Last Updated ${res.data.modified_date_formatted} by ${res.data.modified_author}`;
            }
          }
          
          // Reload the image to show the rotation
          const item = itemsById.get(String(activeId));
          if (item && modalImg) {
            // Force image reload with cache buster
            const timestamp = new Date().getTime();
            const separator = (item.full || item.thumb).includes('?') ? '&' : '?';
            const newSrc = (item.full || item.thumb) + separator + 'v=' + timestamp;
            
            // Create a new image to preload and ensure it loads
            const tempImg = new Image();
            tempImg.onload = () => {
              modalImg.src = newSrc;
              
              // Also update the gallery thumbnail
              const galleryTile = grid.querySelector(`[data-id="${activeId}"] img`);
              if (galleryTile) {
                galleryTile.src = newSrc;
              }
              
              rotateBtn.textContent = '↺';
              rotateBtn.style.transform = 'rotate(0deg)';
              rotateBtn.disabled = false;
            };
            tempImg.onerror = () => {
              // Even if preload fails, try to load it anyway
              modalImg.src = newSrc;
              // Also update the gallery thumbnail
              const galleryTile = grid.querySelector(`[data-id="${activeId}"] img`);
              if (galleryTile) {
                galleryTile.src = newSrc;
              }
              rotateBtn.textContent = '↺';
              rotateBtn.style.transform = 'rotate(0deg)';
              rotateBtn.disabled = false;
            };
            tempImg.src = newSrc;
          } else {
            rotateBtn.textContent = '↺';
            rotateBtn.style.transform = 'rotate(0deg)';
            rotateBtn.disabled = false;
          }
        }
      })
      .catch(err => {

        showToast(heirgaprDashboard.i18n.networkErrorRotating, 'error');
        rotateBtn.textContent = '↺';
        rotateBtn.style.transform = 'rotate(0deg)';
        rotateBtn.disabled = false;
      });
    });
  }

  // --- Share button handler ---
  const shareBtn = document.getElementById('heirgapr-share');
  if (shareBtn) {
    // Hide share button if user doesn't have can_share capability or sharing is paused
    if (!isSharingEnabled()) {
      shareBtn.style.display = 'none';
    } else {
      shareBtn.addEventListener('click', () => {
        if (!activeId) return;
        
        // Public access users cannot create shares
        if (window.HEIRLOOM_LIMITS?.isPublicAccess) {
          showToast(heirgaprDashboard.i18n.onlyAuthenticatedCanShare, 'info');
          return;
        }
        
        // Double-check sharing is still enabled (status could change)
        if (!isSharingEnabled()) {
          showToast(heirgaprDashboard.i18n.sharingCurrentlyPaused, 'info');
          return;
        }
        
        const item = itemsById.get(String(activeId));
        if (!item) return;
        // Share with configured expiration for all users
        const expirationDays = heirgaprDashboard?.shareExpirationDays || 30;
        shareGallery('image', activeId, item.title || item.filename, expirationDays);
      });
    }
  }

  // --- Share Dialog: Display share dialog with pre-created URL ---
  function showShareDialog(shareUrl, shareTitle, itemName) {
    // Create backdrop
    const backdrop = document.createElement('div');
    backdrop.className = 'heirgapr-share-backdrop';
    
    // Create modal container
    const modal = document.createElement('div');
    modal.className = 'heirgapr-share-modal';
    
    modal.innerHTML = `
      <div class="heirgapr-share-modal-content">
        <div class="heirgapr-share-modal-header">
          <h3>Share ${itemName === 'album' ? 'Album' : itemName === 'person' ? 'Person' : 'Photo'}</h3>
          <button type="button" class="btn-close" aria-label="Close">&times;</button>
        </div>
        
        <div class="heirgapr-share-modal-body">
          <div class="heirgapr-share-modal-info">
            <strong>✨ Share with Anyone:</strong> This link can be shared with anyone, even those without an account. They can view this ${itemName === 'album' ? 'album' : itemName === 'person' ? 'person' : 'photo'} without logging in.
          </div>
          
          <div class="heirgapr-share-modal-url-box">
            <p>${shareUrl.replace(/</g, '&lt;').replace(/>/g, '&gt;')}</p>
          </div>
          
          <p class="heirgapr-share-modal-description">What would you like to do?</p>
        </div>
        
        <div class="heirgapr-share-modal-footer">
          <button type="button" class="btn btn-secondary heirgapr-share-modal-cancel">Cancel</button>
          <button type="button" class="btn btn-secondary-outline heirgapr-share-modal-copy" id="heirgapr-share-copy-btn">📋 Copy Link</button>
          <button type="button" class="btn btn-primary heirgapr-share-modal-share" id="heirgapr-share-share-btn">↗️ Share</button>
        </div>
      </div>
    `;
    
    document.body.appendChild(backdrop);
    document.body.appendChild(modal);
    
    const copyBtn = modal.querySelector('#heirgapr-share-copy-btn');
    const shareBtn = modal.querySelector('#heirgapr-share-share-btn');
    const cancelBtn = modal.querySelector('.heirgapr-share-modal-cancel');
    const closeBtn = modal.querySelector('.btn-close');
    
    const closeModal = () => {
      modal.remove();
      backdrop.remove();
    };
    
    copyBtn.addEventListener('click', () => {
      const temp = document.createElement('textarea');
      temp.value = shareUrl;
      temp.style.position = 'fixed';
      temp.style.opacity = '0';
      document.body.appendChild(temp);
      temp.select();
      document.execCommand('copy');
      document.body.removeChild(temp);
      showToast(heirgaprDashboard.i18n.shareLinkCopied, 'success');
      closeModal();
    });
    
    shareBtn.addEventListener('click', () => {
      if (navigator.share) {
        navigator.share({
          title: shareTitle,
          text: `Check out this ${itemName}!`,
          url: shareUrl
        }).then(() => {
          closeModal();
        }).catch(err => {
          if (err.name !== 'AbortError') {

          }
        });
      } else {
        showToast(heirgaprDashboard.i18n.shareNotAvailable, 'info');
        closeModal();
      }
    });
    
    cancelBtn.addEventListener('click', closeModal);
    closeBtn.addEventListener('click', closeModal);
    
    // Close on backdrop click
    backdrop.addEventListener('click', closeModal);
  }

  window.shareGallery = function(type, targetId, targetName, expiration) {
    // Default: configured expiration days for all users (no pro/free tier)
    if (expiration === undefined) {
      expiration = heirgaprDashboard?.shareExpirationDays || 30;
    }
    
    // First, create the share link via AJAX
    const data = {
      type: type,
      target_id: parseInt(targetId),
      expiration_days: expiration
    };
    
    ajax('heirgapr_create_share', data)
      .then(res => {
        if (res.success && res.data?.share_url) {
          const shareUrl = res.data.share_url;
          const shareTitle = `Share ${type === 'album' ? 'Album' : type === 'person' ? 'Person' : 'Photo'}`;
          const itemType = type === 'album' ? 'album' : type === 'person' ? 'person' : 'photo';
          
          // Show nice share dialog with copy and native share options
          showShareDialog(shareUrl, shareTitle, itemType);
        } else {
          showToast(heirgaprDashboard.i18n.shareCreationFailed, 'error');
        }
      })
      .catch(err => {

        showToast(heirgaprDashboard.i18n.errorCreatingShare, 'error');
      });
  };


  // --- Delete button handler with Bootstrap confirmation ---
  const deleteBtn = document.getElementById('heirgapr-delete');
  if (deleteBtn) {
    deleteBtn.addEventListener('click', () => {

      if (!activeId) {

        return;
      }
      
      // Validate image still exists and isn't deleted before showing delete confirmation
      ajax('heirgapr_validate_image', { id: activeId })
        .then(res => {

          if (!res.success || !res.data?.exists) {
            // Image is deleted, show error modal instead of delete confirmation
            currentImageDeleted = true;
            showConfirmModal(
              'Image Has Been Deleted',
              'This image has been deleted. Please refresh the page to continue.',
              () => {
                location.reload();
              },
              'Refresh Page',
              'Cancel'
            );
            return;
          }
          


          
          // Image exists, proceed with delete confirmation
          showDeleteConfirmation();
        })
        .catch(() => {
          // Validation failed, assume image exists and proceed with delete
          showDeleteConfirmation();
        });
      
      function showDeleteConfirmation() {
        // Fetch current settings to check recovery status (fallback to window var if available)
        const recoveryEnabledVar = window.HEIRLOOM_LIMITS?.enableImageRecovery;
        
        // If we don't have the setting from frontend, fetch it from backend
        if (recoveryEnabledVar === undefined) {
          ajax('heirgapr_get_limits').then(res => {
            if (res.success && res.data) {
              const recoveryEnabled = res.data.enableImageRecovery ?? true;
              buildDeleteModal(recoveryEnabled);
            } else {
              // Default to true if fetch fails
              buildDeleteModal(true);
            }
          }).catch(() => {
            buildDeleteModal(true);
          });
        } else {
          buildDeleteModal(recoveryEnabledVar);
        }
        
        function buildDeleteModal(recoveryEnabled) {
          const confirmHtml = `
          <div class="heirloom-ui modal" id="heirgapr-delete-confirm" role="dialog" aria-labelledby="heirgapr-delete-confirm-title">
            <div class="heirgapr-modal-backdrop"></div>
            <div class="modal-dialog">
              <div class="modal-content">
                <div class="heirgapr-modal-header">
                  <span id="heirgapr-delete-confirm-title">Confirm Delete</span>
                  <button type="button" class="btn-close heirgapr-modal-close" id="heirgapr-delete-close" data-heirloom-dismiss="modal" aria-label="Close">&times;</button>
                </div>
                <div class="heirgapr-modal-body">
                  <p id="heirgapr-delete-trash-msg" style="${recoveryEnabled ? '' : 'display:none;'}">Are you sure you want to delete this image?</p>
                  <p id="heirgapr-delete-perm-msg" style="${recoveryEnabled ? 'display:none;' : ''}">Are you sure you want to permanently delete this image? This cannot be undone.</p>
                </div>
                <div class="heirgapr-modal-footer">
                  <button type="button" class="btn btn-outline-secondary" id="heirgapr-delete-cancel" data-heirloom-dismiss="modal">Cancel</button>
                  <button type="button" class="btn btn-danger" id="heirgapr-confirm-delete">Delete Image</button>
                </div>
              </div>
            </div>
          </div>
        `;
        
        // Remove existing modal if present
        const existingModal = document.getElementById('heirgapr-delete-confirm');
        if (existingModal) existingModal.remove();
        
        // Add modal to page
        document.body.insertAdjacentHTML('beforeend', confirmHtml);
        const modal = document.getElementById('heirgapr-delete-confirm');
        


        
        // Open modal using HeirloomUI system


        
        if (window.HeirloomUI && window.HeirloomUI.openModal) {

          window.HeirloomUI.openModal(modal);
          
          // Check modal state after opening
          setTimeout(() => {



          }, 100);
        } else {

          // Fallback: manually show the modal
          modal.classList.add('show');
          modal.style.display = 'block';
        }
        
        // Handle confirm delete
        const confirmBtn = document.getElementById('heirgapr-confirm-delete');
        if (confirmBtn) {
          confirmBtn.addEventListener('click', (e) => {

            e.preventDefault();
            e.stopPropagation();
            deleteBtn.disabled = true;
            deleteBtn.textContent = 'Deleting...';
            
            // Close the delete confirmation modal

            if (window.HeirloomUI && window.HeirloomUI.closeModal) {

              window.HeirloomUI.closeModal(modal);
            } else {

              modal.classList.remove('show');
            }
            
            // Close the main image viewer modal too

            const mainModal = document.getElementById('heirgapr-modal');
            if (mainModal) {
              mainModal.classList.remove('show');
              mainModal.style.display = 'none';  // CRITICAL: Hide the modal completely
              mainModal.style.pointerEvents = 'none';  // CRITICAL: Disable modal so clicks pass through
              mainModal.style.zIndex = '-1';  // CRITICAL: Put modal below everything
              if ('inert' in mainModal) {
                mainModal.inert = true;
              }
              mainModal.setAttribute('aria-hidden', 'true');
            }
            
            // CRITICAL: Reset grid to be clickable again
            if (grid) {
              grid.style.pointerEvents = 'auto';  // Grid is now the top interactive layer
              grid.style.zIndex = 'auto';

            }
            

            ajax('heirgapr_soft_delete', { id: activeId })
            .then(res => {


              if (handleAjaxError(res)) {
                deleteBtn.textContent = 'Delete';
                deleteBtn.disabled = false;
                return;
              }

              if (res.success) {
  

                // Refresh the deleted count in trash toggle
                ajax('heirgapr_get_deleted_count', {})
                .then(res => {
                  if (res.success) {
                    deletedImageCount = res.data.deleted_count || 0;
                    const countText = document.getElementById('heirgapr-deleted-count-text');
                    if (countText) {
                      countText.textContent = `Trash (${deletedImageCount})`;
                    }
                  }
                })
                .catch(err => {
          // Silently handle error
        });
                
                // Reload gallery and ensure counter updates
                load(true).then(() => {

                  updateImageCounter();
                });
              }
            })
            .catch(err => {

              showToast('Network error deleting image', 'error');
              deleteBtn.textContent = 'Delete';
              deleteBtn.disabled = false;
                
                // Reopen the image modal on error
                if (mainModal) {
                  mainModal.classList.add('show');
                  if ('inert' in mainModal) {
                    mainModal.inert = false;
                  }
                  mainModal.removeAttribute('aria-hidden');
                }
            });
          });
        }
        
        
        // Handle close button
        const closeBtn = document.getElementById('heirgapr-delete-close');
        if (closeBtn) {
          closeBtn.addEventListener('click', (e) => {

            e.preventDefault();
            e.stopPropagation();
            if (window.HeirloomUI && window.HeirloomUI.closeModal) {
              window.HeirloomUI.closeModal(modal);
            } else {
              modal.classList.remove('show');
            }
          });
        }
        
        // Handle cancel button
        const cancelBtn = document.getElementById('heirgapr-delete-cancel');
        if (cancelBtn) {
          cancelBtn.addEventListener('click', (e) => {

            e.preventDefault();
            e.stopPropagation();
            if (window.HeirloomUI && window.HeirloomUI.closeModal) {
              window.HeirloomUI.closeModal(modal);
            } else {
              modal.classList.remove('show');
            }
          });
        }
        
        // Close modal when clicking backdrop
        modal.addEventListener('click', (e) => {
          if (e.target.id === 'heirgapr-delete-confirm' || e.target.classList.contains('heirgapr-modal-backdrop')) {
            if (window.HeirloomUI && window.HeirloomUI.closeModal) {
              window.HeirloomUI.closeModal(modal);
            } else {
              modal.classList.remove('show');
            }
          }
        });
        }
      }
    });

  }

  // --- Save button handler ---
  const saveBtn = document.getElementById('heirgapr-save');
  if (saveBtn) {
    saveBtn.addEventListener('click', () => {
      if (!activeId) return;
      
      saveBtn.disabled = true;
      saveBtn.textContent = 'Saving...';
      
      // Get limits for metadata (passed to backend for validation)
      const metadata = {
        id: activeId,
        expected_modified: currentImagePostModified,
        album_limit: 999999,
        people_limit: 999999,
      };
      
      // Collect standard field values from the modal dynamically
      // Standard fields have IDs like heirgapr-{field_key}
      // Modal is dynamically rendered by renderEditField(), which uses field.field_key to generate IDs
      const standardFieldMap = {
        'title': 'title',
        'caption': 'caption',
        'location': 'location',
        'certainty': 'certainty'
      };
      
      Object.entries(standardFieldMap).forEach(([fieldKey, metaKey]) => {
        const input = document.getElementById(`heirgapr-${metaKey}`);
        console.log(`Looking for #heirgapr-${metaKey}:`, input);
        if (input) {
          console.log('  - Found element:', {
            tagName: input.tagName,
            type: input.type,
            value: input.value,
            textContent: input.textContent,
            innerHTML: input.innerHTML,
            className: input.className
          });
          const finalValue = input.value || input.textContent || '';
          metadata[fieldKey] = finalValue;
          console.log(`  - Set metadata[${fieldKey}] = "${finalValue}"`);
        } else {
          console.log('  - Element NOT FOUND');
        }
      });
      
      // DEBUG: Log metadata collection
      console.log('Collected metadata before save:', metadata);
      
      // Special handling for date field: detect which mode is active and collect appropriate values
      // Look for any date section that has the heirgapr-visible class
      const dateYearSection = document.querySelector('[id^="heirgapr-date-year-section"][class*="heirgapr-visible"]');
      const dateFullSection = document.querySelector('[id^="heirgapr-date-full-section"][class*="heirgapr-visible"]');
      
      if (dateFullSection) {
        // Full date mode is active
        const fullDateInput = dateFullSection.querySelector('input[type="date"]');
        if (fullDateInput && fullDateInput.value) {
          metadata.date = fullDateInput.value;
          metadata.heirgapr_full_date = 1;
          // Extract year from full date
          const year = fullDateInput.value.split('-')[0];
          metadata.year = parseInt(year) || -1;

        }
      } else if (dateYearSection) {
        // Year-only mode is active
        const yearInput = dateYearSection.querySelector('input[type="number"]');
        if (yearInput && yearInput.value) {
          metadata.year = parseInt(yearInput.value) || -1;
          metadata.heirgapr_full_date = 0;
          metadata.date = '';
          // CRITICAL: Send the original year value for proper change detection
          metadata.original_year = (modalFormState.date?.year || '') ? parseInt(modalFormState.date.year) : -1;
        } else {
        }
      } else {
        // Fallback: try to find any year input on the page
        const anyYearInput = document.getElementById('heirgapr-year-edit');
      }
      
      // Handle albums - read from DOM pills or select
      const albumTagsEl = document.getElementById('heirgapr-album-tags');
      if (albumTagsEl) {
        const albums = Array.from(albumTagsEl.querySelectorAll('[data-album]'))
          .map(pill => pill.getAttribute('data-album'));
        metadata.albums = albums.join(', ');
      }
      
      // Handle people - read from DOM pills or select
      const peopleTagsEl = document.getElementById('heirgapr-people-tags');
      if (peopleTagsEl) {
        const people = Array.from(peopleTagsEl.querySelectorAll('[data-person]'))
          .map(pill => pill.getAttribute('data-person'));
        metadata.people = people.join(', ');
      }
      
      // Collect custom metadata field values (IDs like heirgapr-custom-{slug})
      const customFields = document.querySelectorAll('input[id^="heirgapr-custom-"], textarea[id^="heirgapr-custom-"], select[id^="heirgapr-custom-"]');
      const customMetadata = {};
      customFields.forEach(field => {
        // Extract slug from id: heirgapr-custom-{slug}
        const matches = field.id.match(/^heirgapr-custom-(.+)$/);
        if (matches && matches[1]) {
          const slug = matches[1];
          
          // Special handling for checkbox fields
          if (field.type === 'checkbox') {
            customMetadata[slug] = field.checked ? '1' : '';
          } else {
            customMetadata[slug] = field.value || '';
          }
        }
      });
      
      // Add custom metadata to the payload as JSON string
      if (Object.keys(customMetadata).length > 0) {
        metadata.custom_metadata = JSON.stringify(customMetadata);
      }
      
      // Include field structure hash for stale-data detection
      const hashToSend = window.currentFieldStructureHash || null;
      if (hashToSend) {
        metadata.fieldStructureHash = hashToSend;
      }
      
      ajax('heirgapr_save_meta', metadata)
      .then(res => {
        // Handle known conflict types BEFORE generic error handler
        // so staleness/deleted errors show proper UI instead of generic error

        // Handle field structure hash mismatch (addon fields changed since page load)
        if (!res.success && res.data?.type === 'stale_field_structure') {
          showConfirmModal(
            'Refresh Required',
            'Please refresh the page and try again.',
            () => {
              location.reload();
            },
            'Refresh Page',
            'Cancel'
          );
          saveBtn.textContent = 'Save';
          saveBtn.disabled = false;
          return;
        }

        // Handle staleness (image modified since page load)
        if (!res.success && res.data?.type === 'stale') {
          showConfirmModal(
            'Image Has Changed',
            'This image was modified (conflict detected). Please refresh the page to see the latest version before editing.',
            () => {
              location.reload();
            },
            'Refresh Page',
            'Cancel'
          );
          saveBtn.textContent = 'Save';
          saveBtn.disabled = false;
          return;
        }
        
        // Handle deleted image
        if (!res.success && res.data?.type === 'deleted') {
          currentImageDeleted = true;  // Mark image as deleted
          showConfirmModal(
            'Image Has Been Deleted',
            'This image has been deleted. Please refresh the page to continue.',
            () => {
              location.reload();
            },
            'Refresh Page',
            'Cancel'
          );
          saveBtn.textContent = 'Save';
          saveBtn.disabled = false;
          return;
        }

        // Handle generic errors (auth, permissions, server errors, etc.)
        if (handleAjaxError(res)) {
          saveBtn.textContent = 'Save';
          saveBtn.disabled = false;
          return;
        }

        if (!res.success) {
          // Handle JSON error response (limit reached, conflicts, etc.)
          const errMessage = res.data?.message || 'Failed to save metadata';
          
          // Check if this is a limit error and handle with modal + context
          if (res.data?.limit_type === 'albums') {
            showLimitReachedModal('albums', {
              action: 'add-albums-to-photo',
              count: parseInt(res.data?.attempting_to_add) || 1
            });
          } else if (res.data?.limit_type === 'people') {
            showLimitReachedModal('people', {
              action: 'add-people-to-photo',
              count: parseInt(res.data?.attempting_to_add) || 1
            });
          } else {
            showToast(errMessage, 'error');
          }
          
          saveBtn.textContent = 'Save';
          saveBtn.disabled = false;
          return;
        }

        if (res.success) {
          // Update stored timestamp to the newly saved post_modified
          // This prevents false staleness errors on subsequent edits in the same modal session
          if (res.data?.post_modified) {
            currentImagePostModified = res.data.post_modified;
          }
          
          // Update the item in itemsById with new metadata
          const item = itemsById.get(String(activeId));
          if (item) {
            // Update post_modified so reopening the image uses the correct timestamp
            item.post_modified = res.data?.post_modified || currentImagePostModified;
            
            item.caption = metadata.caption;
            item.year = metadata.year;
            item.location = metadata.location;
            item.certainty = metadata.certainty;
            item.title = metadata.title;  // Changed from heirgapr_image_title to title
            // Convert string to array for consistency
            item.albums = metadata.albums ? metadata.albums.split(',').map(s => s.trim()).filter(s => s) : [];
            item.people = metadata.people ? metadata.people.split(',').map(s => s.trim()).filter(s => s) : [];
            
            // Update full date object if month/day are present
            if (metadata.month && metadata.day && metadata.year > 0) {
              item.user_date = {
                year: metadata.year,
                month: metadata.month,
                day: metadata.day
              };
            } else {
              item.user_date = null;
            }
          }
          
          saveBtn.textContent = 'Save';
          saveBtn.disabled = false;
          showToast(heirgaprDashboard.i18n.imageMetadataSaved, 'success');
          
          // Update the modified info section if save returned new data
          if (res.data?.modified_date_formatted && res.data?.modified_author) {
            const modifiedLine = document.getElementById('heirgapr-info-modified-line');
            if (modifiedLine) {
              modifiedLine.textContent = `Last Updated ${res.data.modified_date_formatted} by ${res.data.modified_author}`;
            }
          }
          
          // State arrays are now local to initializeAlbumsAndPeople(), will re-initialize on next image click
          
          // Clear unsaved changes flag and update initial state
          hasUnsavedChanges = false;
          captureInitialFormState();
          
          // Trigger hook for add-ons to recapture their initial state after save
          if (window.heirgapr && window.heirgapr.hooks) {
            window.heirgapr.hooks.doAction('heirgapr_metadata_saved', { imageId: activeId });
          }
          
          // Re-render the gallery tile with updated data
          if (grid && item) {
            const existingTile = grid.querySelector(`[data-id="${activeId}"]`);
            if (existingTile) {
              const newTile = renderTile(item);
              existingTile.replaceWith(newTile);
            }
          }
          
          // Refresh filter dropdowns to include any newly added albums/people/years
          refreshFilterDropdowns();
        }
      })
      .catch(err => {
        showToast(heirgaprDashboard.i18n.networkErrorSavingMetadata, 'error');
        saveBtn.textContent = 'Save';
        saveBtn.disabled = false;
      });
    });
  }

  // --- Render a single gallery tile (with click handler for modal) ---
  function renderTile(item) {
    itemsById.set(String(item.id), item); // Ensure all grid images are in itemsById
    const d = document.createElement('div');
    d.className = 'heirgapr-tile';
    d.dataset.id = item.id;

    // Checkbox overlay for bulk selection (requires can_edit_photo_metadata AND can_delete_photos)
    const hasEditMetadata = userHasCapability('can_edit_photo_metadata');
    const hasDeletePhotos = userHasCapability('can_delete_photos');
    if (hasEditMetadata && hasDeletePhotos) {
      const checkboxOverlay = document.createElement('div');
      checkboxOverlay.className = 'heirgapr-tile-checkbox-overlay';
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.className = 'heirgapr-tile-checkbox';
      checkbox.dataset.imageId = item.id;
      checkbox.addEventListener('click', (e) => {
        e.stopPropagation();
        handleImageCheckbox(item.id, checkbox.checked, e.shiftKey);
      });
      checkboxOverlay.appendChild(checkbox);
      d.appendChild(checkboxOverlay);
    }

    // Frame for square aspect ratio
    const frame = document.createElement('div');
    frame.className = 'heirgapr-tile-frame';

    const img = document.createElement('img');
    // For single image shares, use full image; otherwise use thumbnail
    const isSingleImageShare = window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareType === 'image';
    img.src = isSingleImageShare ? item.full : item.thumb;
    img.alt = item.title || `Photo ${item.id}`;
    img.style.width = '100%';
    img.style.height = '100%';
    img.style.objectFit = 'contain';
    img.style.display = 'block';

    frame.appendChild(img);
    d.appendChild(frame);

    // Render smart adaptive metadata using dedicated formatter
    const meta = document.createElement('div');
    meta.className = 'heirgapr-tile-meta';
    
    // For public single-image shares, use structured field-based format
    if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareType === 'image') {
      const fields = formatPublicShareMetadata(item);
      fields.forEach(field => {
        const fieldContainer = document.createElement('div');
        fieldContainer.className = 'heirgapr-tile-meta-field';
        
        const label = document.createElement('div');
        label.className = 'heirgapr-tile-meta-field-label';
        label.textContent = field.label;
        
        const value = document.createElement('div');
        value.className = 'heirgapr-tile-meta-field-value';
        value.textContent = field.value;
        
        fieldContainer.appendChild(label);
        fieldContainer.appendChild(value);
        meta.appendChild(fieldContainer);
      });
    } else {
      // Standard format for non-public views
      const metaInfo = formatTileMetadata(item);
      
      // Render line 1 if it has content
      if (metaInfo.line1) {
        const line1 = document.createElement('div');
        line1.className = 'heirgapr-tile-meta-line';
        line1.textContent = metaInfo.line1;
        meta.appendChild(line1);
      }
      
      // Render line 2 if it has content
      if (metaInfo.line2) {
        const line2 = document.createElement('div');
        line2.className = 'heirgapr-tile-meta-line';
        line2.textContent = metaInfo.line2;
        meta.appendChild(line2);
      }
    }

    d.appendChild(meta);

    // Attach click handler for modal (but not if clicking checkbox or in public single-image share mode)
    d.addEventListener('click', (e) => {

      // Skip modal for public single-image shares
      if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareType === 'image') {
        return;
      }
      
      if (!e.target.closest('.heirgapr-tile-checkbox-overlay')) {
        openModal(item.id);
      } else {

      }
    });

    return d;
  }

  // ========================================
  // BULK ACTIONS - Selection Management
  // ========================================
  const selectedImageIds = new Set();
  let bulkBar = null;
  
  /**
   * Ensures all checkbox listeners are properly attached.
   * This fixes the issue where modal close removes event listeners.
   * Uses event delegation on the grid so listeners persist even if modal manipulates the DOM.
   */
  function ensureCheckboxListeners() {
    if (!grid) return;
    
    // Check if grid already has delegation listener (stored as a property)
    if (grid._hasCheckboxDelegation) {
      return;
    }
    
    // Use event delegation on the grid element
    const gridClickHandler = (e) => {
      const checkbox = e.target.closest('.heirgapr-tile-checkbox');
      if (!checkbox) return;
      
      // Make sure this is actually a checkbox click
      if (e.target !== checkbox) return;
      
      e.stopPropagation();
      const imageId = parseInt(checkbox.dataset.imageId);
      handleImageCheckbox(imageId, checkbox.checked, e.shiftKey);
    };
    
    grid.addEventListener('click', gridClickHandler, true); // Use capture phase
    grid._hasCheckboxDelegation = true;
    grid._checkboxDelegationHandler = gridClickHandler;
  }
  
  /**
   * Validates and restores bulk selection UI if it's in a broken state.
   * Called after modal closes or when bulk bar needs to be shown.
   */
  function validateAndRestoreBulkUI() {
    // If nothing is selected, nothing to restore
    if (selectedImageIds.size === 0) return;
    
    const limits = window.HEIRLOOM_LIMITS || {};
    if (limits.isPro !== true) return;
    
    // Check if bulk bar exists in DOM
    if (!bulkBar || !document.body.contains(bulkBar)) {
      bulkBar = null;
      updateBulkBar(); // Will recreate it
    }
    
    // Check if checkboxes exist for all selected images
    if (grid) {
      selectedImageIds.forEach(imageId => {
        const tile = grid.querySelector(`[data-id="${imageId}"]`);
        if (tile && !tile.querySelector('.heirgapr-tile-checkbox')) {
          // Checkbox missing, rebuild it
          const checkboxOverlay = document.createElement('div');
          checkboxOverlay.className = 'heirgapr-tile-checkbox-overlay';
          const checkbox = document.createElement('input');
          checkbox.type = 'checkbox';
          checkbox.className = 'heirgapr-tile-checkbox';
          checkbox.dataset.imageId = imageId;
          checkbox.checked = true;
          checkbox.addEventListener('click', (e) => {
            e.stopPropagation();
            handleImageCheckbox(imageId, checkbox.checked, e.shiftKey);
          });
          checkboxOverlay.appendChild(checkbox);
          checkboxOverlay.classList.add('heirgapr-checkbox-selected');
          tile.insertBefore(checkboxOverlay, tile.firstChild);
        }
      });
    }
  }
  
  /**
   * Ensures the bulk bar element exists in the DOM and is properly initialized.
   * This is a failsafe to prevent issues where modal close or DOM manipulation breaks bulk bar.
   */
  function ensureBulkBarExists() {
    const limits = window.HEIRLOOM_LIMITS || {};
    if (limits.isPro !== true) return;
    
    // If bulk bar doesn't exist or is not in DOM, create it
    if (!bulkBar || !document.body.contains(bulkBar)) {
      // Mark as null so updateBulkBar will recreate it
      bulkBar = null;
      updateBulkBar();
      
      // Extra verification: if updateBulkBar didn't create it, something is wrong
      if (!bulkBar) {
        console.warn('[Heirloom] Failed to create bulk action bar - permissions may be missing');
      }
    }
  }
  let lastSelectedImageId = null; // Track for shift-click range selection

  function handleImageCheckbox(imageId, isChecked, shiftKey = false) {

    
    // SAFETY: Validate bulk UI is in good state before handling selection
    validateAndRestoreBulkUI();
    
    // EXTRA SAFETY: Ensure bulk bar exists BEFORE we modify selections
    // This prevents the issue where modal close somehow breaks bulk bar creation
    ensureBulkBarExists();
    
    const wasEmpty = selectedImageIds.size === 0;
    
    // Handle shift-click range selection
    if (shiftKey && lastSelectedImageId !== null) {
      const allTiles = Array.from(grid.querySelectorAll('.heirgapr-tile'));
      const lastTileIndex = allTiles.findIndex(t => t.dataset.id === String(lastSelectedImageId));
      const currentTileIndex = allTiles.findIndex(t => t.dataset.id === String(imageId));
      
      if (lastTileIndex !== -1 && currentTileIndex !== -1) {
        const startIndex = Math.min(lastTileIndex, currentTileIndex);
        const endIndex = Math.max(lastTileIndex, currentTileIndex);
        
        // Select all tiles in range
        for (let i = startIndex; i <= endIndex; i++) {
          const tile = allTiles[i];
          const tileId = parseInt(tile.dataset.id);
          selectedImageIds.add(tileId);
          
          const checkbox = tile.querySelector('.heirgapr-tile-checkbox');
          if (checkbox) checkbox.checked = true;
          
          const overlay = tile.querySelector('.heirgapr-tile-checkbox-overlay');
          if (overlay) overlay.classList.add('heirgapr-checkbox-selected');
        }
        
        lastSelectedImageId = imageId;
        updateBulkBar();
        updateImageCounter();
        return;
      }
    }
    
    // Normal single-click selection
    if (isChecked) {
      selectedImageIds.add(imageId);
    } else {
      selectedImageIds.delete(imageId);
    }
    
    lastSelectedImageId = imageId;
    
    // Update overlay visibility for this specific tile
    const tile = document.querySelector(`[data-id="${imageId}"]`);
    if (tile) {
      const overlay = tile.querySelector('.heirgapr-tile-checkbox-overlay');
      if (overlay) {
        if (isChecked) {
          overlay.classList.add('heirgapr-checkbox-selected');
        } else {
          overlay.classList.remove('heirgapr-checkbox-selected');
        }
      }
    }
    
    // Show hint on first selection
    if (wasEmpty && selectedImageIds.size > 0) {
      showToast(heirgaprDashboard.i18n.selectActionAbove, 'info');
    }
    
    updateBulkBar();
    updateImageCounter(); // Refresh counter to show/hide Clear button
  }

  function createBulkActionBar() {
    const bar = document.createElement('div');
    bar.id = 'heirgapr-bulk-action-bar';
    bar.className = 'heirgapr-bulk-action-bar';
    bar.innerHTML = `
      <div class="heirgapr-bulk-bar-title">Bulk Actions</div>
      <div class="heirgapr-bulk-bar-content">
        <div class="heirgapr-bulk-bar-left">
          <span class="heirgapr-bulk-count">0 images selected</span>
        </div>
        <div class="heirgapr-bulk-bar-center">
          <button id="heirgapr-bulk-select-all-visible" class="heirgapr-select-all-btn" title="Select all visible images">Select All Visible</button>
          <button id="heirgapr-bulk-clear-in-bar" class="heirgapr-clear-selection-btn" title="Deselect all images">Deselect All</button>
        </div>
        <div class="heirgapr-bulk-bar-right">
          <div class="heirgapr-bulk-actions-dropdown" id="heirgapr-bulk-actions-dropdown">
            <button class="heirgapr-bulk-actions-toggle" title="Choose an action for selected images">📋 Actions ▼</button>
            <div class="heirgapr-bulk-actions-menu">
              <button class="heirgapr-bulk-menu-item" id="heirgapr-bulk-action-people" data-action="people" title="Add or remove people from selected images">👤 Manage People</button>
              <button class="heirgapr-bulk-menu-item" id="heirgapr-bulk-action-albums" data-action="albums" title="Add or remove albums for selected images">📸 Manage Albums</button>
              <button class="heirgapr-bulk-menu-item" id="heirgapr-bulk-action-location" data-action="location" title="Set location for selected images">📍 Set Location</button>
              <button class="heirgapr-bulk-menu-item" id="heirgapr-bulk-action-date" data-action="date" title="Set date for selected images">📅 Set Date</button>
              <div style="border-top:1px solid #dee2e6; margin:6px 0;"></div>
              <button class="heirgapr-bulk-menu-item" data-action="clear-metadata" title="Remove all metadata from selected images" style="color:#dc3545; font-weight:600;">⚠️ Clear All Metadata</button>
            </div>
          </div>
          <button id="heirgapr-bulk-restore-btn" class="heirgapr-bulk-restore-btn" title="Restore selected images from trash" style="display:none;">↩️ Restore</button>
          <button id="heirgapr-bulk-delete-btn" class="heirgapr-bulk-delete-btn" title="Permanently delete selected images">🗑️ Delete</button>
        </div>
      </div>
    `;
    return bar;
  }

  function updateBulkBar() {
    // Bulk actions require BOTH can_edit_photo_metadata AND can_delete_photos permissions
    // CSS class handles visibility; this just manages functionality if visible
    const limits = window.HEIRLOOM_LIMITS || {};
    
    const hasEditMetadata = userHasCapability('can_edit_photo_metadata');
    const hasDeletePhotos = userHasCapability('can_delete_photos');
    
    if (!hasEditMetadata || !hasDeletePhotos) {
      return;
    }
    
    // SAFETY CHECK: If bulkBar was removed from DOM (e.g., by modal close), recreate it
    if (bulkBar && !document.body.contains(bulkBar)) {
      bulkBar = null;
    }
    
    // SAFETY CHECK: If checkboxes are missing from tiles, they need to be re-created
    if (bulkBar && selectedImageIds.size > 0) {
      const missingCheckboxes = grid && grid.querySelectorAll('.heirgapr-tile:not(:has(.heirgapr-tile-checkbox))');
      if (missingCheckboxes && missingCheckboxes.length > 0) {
        // Checkboxes were removed, rebuild them
        missingCheckboxes.forEach(tile => {
          const tileId = parseInt(tile.dataset.id);
          if (tileId) {
            // Create checkbox overlay
            const checkboxOverlay = document.createElement('div');
            checkboxOverlay.className = 'heirgapr-tile-checkbox-overlay';
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.className = 'heirgapr-tile-checkbox';
            checkbox.dataset.imageId = tileId;
            checkbox.checked = selectedImageIds.has(tileId);
            checkbox.addEventListener('click', (e) => {
              e.stopPropagation();
              handleImageCheckbox(tileId, checkbox.checked, e.shiftKey);
            });
            checkboxOverlay.appendChild(checkbox);
            tile.insertBefore(checkboxOverlay, tile.firstChild);
          }
        });
      }
    }
    
    if (!bulkBar) {
      bulkBar = createBulkActionBar();
      
      // CRITICAL: Verify appendChild succeeded before proceeding
      try {
        document.body.appendChild(bulkBar);
      } catch (e) {
        console.error('[Heirloom] Failed to append bulk bar to body:', e);
        bulkBar = null;
        return;
      }
      
      // Verify it's actually in the DOM
      if (!document.body.contains(bulkBar)) {
        console.error('[Heirloom] Bulk bar not found in DOM after appendChild');
        bulkBar = null;
        return;
      }
      
      // Apply filter field visibility to bulk actions now that they're in DOM
      applyFilterFieldsVisibility();
      
      // Toggle dropdown menu
      const toggle = bulkBar.querySelector('.heirgapr-bulk-actions-toggle');
      const menu = bulkBar.querySelector('.heirgapr-bulk-actions-menu');
      
      toggle.addEventListener('click', (e) => {
        e.stopPropagation();
        menu.style.display = menu.style.display === 'block' ? 'none' : 'block';
      });
      
      // Close menu when clicking outside
      document.addEventListener('click', () => {
        menu.style.display = 'none';
      });
      
      // Handle menu item clicks
      bulkBar.querySelectorAll('.heirgapr-bulk-menu-item').forEach(item => {
        item.addEventListener('click', () => {
          const action = item.dataset.action;
          menu.style.display = 'none';
          
          if (action === 'clear-metadata') {
            handleBulkClearMetadata();
          } else {
            handleBulkMetadataAction(action);
          }
        });
      });
      
      // Event listeners for delete and clear
      document.getElementById('heirgapr-bulk-delete-btn').addEventListener('click', handleBulkDelete);
      document.getElementById('heirgapr-bulk-restore-btn').addEventListener('click', handleBulkRestore);
      
      // Event listener for Select All Visible in bulk bar
      document.getElementById('heirgapr-bulk-select-all-visible').addEventListener('click', () => {
        if (!grid) return;
        const tiles = grid.querySelectorAll('.heirgapr-tile');
        const initialCount = selectedImageIds.size;
        tiles.forEach(tile => {
          const checkbox = tile.querySelector('.heirgapr-tile-checkbox');
          if (checkbox) {
            const imageId = parseInt(checkbox.dataset.imageId);
            if (imageId) {
              selectedImageIds.add(imageId);
              checkbox.checked = true;
              lastSelectedImageId = imageId; // Track for shift-click
            }
          }
        });
        const addedCount = selectedImageIds.size - initialCount;
        updateBulkBar();
        updateImageCounter(); // Update badge in results area
        showToast(`Selected ${tiles.length} visible image${tiles.length !== 1 ? 's' : ''}. Total: ${selectedImageIds.size}`, 'info');
      });
      
      // Event listener for Clear button in bulk bar
      document.getElementById('heirgapr-bulk-clear-in-bar').addEventListener('click', clearBulkSelection);
    }

    const count = selectedImageIds.size;
    const countEl = bulkBar.querySelector('.heirgapr-bulk-count');
    if (countEl) {
      countEl.textContent = count + ' image' + (count !== 1 ? 's' : '') + ' selected';
    }
    
    const selectAllBtn = bulkBar.querySelector('#heirgapr-bulk-select-all-visible');
    const clearBtn = bulkBar.querySelector('#heirgapr-bulk-clear-in-bar');
    if (selectAllBtn) {
      // Disable button if all VISIBLE images are selected
      const visibleCount = grid ? grid.querySelectorAll('.heirgapr-tile').length : 0;
      selectAllBtn.disabled = count >= visibleCount && visibleCount > 0;
    }
    if (clearBtn) {
      // Clear button should always be visible in the bar (it's controlled by bulkBar visibility)
      clearBtn.style.display = 'block';
    }

    if (count > 0) {
      bulkBar.style.display = 'flex';
      // Update all checkboxes to reflect current selection
      document.querySelectorAll('.heirgapr-tile-checkbox').forEach(cb => {
        cb.checked = selectedImageIds.has(parseInt(cb.dataset.imageId));
      });
    } else {
      bulkBar.style.display = 'none';
      document.querySelectorAll('.heirgapr-tile-checkbox').forEach(cb => cb.checked = false);
    }
  }

  function clearBulkSelection() {
    selectedImageIds.clear();
    lastSelectedImageId = null; // Reset for shift-click tracking
    // Remove the selected class from all overlays
    document.querySelectorAll('.heirgapr-tile-checkbox-overlay.heirgapr-checkbox-selected').forEach(overlay => {
      overlay.classList.remove('heirgapr-checkbox-selected');
    });
    // Uncheck all checkboxes
    document.querySelectorAll('.heirgapr-tile-checkbox').forEach(cb => cb.checked = false);
    updateBulkBar();
    updateImageCounter(); // Update results area to hide badge and clear button
  }

  function handleBulkDelete() {
    if (selectedImageIds.size === 0) return;
    
    const ids = Array.from(selectedImageIds);
    
    // Fetch recovery setting to determine correct message
    const recoveryEnabledVar = window.HEIRLOOM_LIMITS?.enableImageRecovery;
    
    const buildMessage = (recoveryEnabled) => {
      if (isSoftDeleted) {
        // In trash mode: always permanent deletion
        return `<p>Delete <strong>${ids.length}</strong> image${ids.length !== 1 ? 's' : ''}?</p><p style="color:#d32f2f;margin-top:12px;"><strong>⚠️ These images will be permanently deleted and cannot be recovered.</strong></p>`;
      } else {
        // In normal mode: depends on recovery setting
        if (!recoveryEnabled) {
          return `<p>Delete <strong>${ids.length}</strong> image${ids.length !== 1 ? 's' : ''}?</p><p style="color:#d32f2f;margin-top:12px;"><strong>⚠️ These images will be permanently deleted and cannot be recovered.</strong></p>`;
        } else {
          return `<p>Delete <strong>${ids.length}</strong> image${ids.length !== 1 ? 's' : ''}?</p><p style="color:#d32f2f;margin-top:12px;"><strong>These images will be moved to trash.</strong></p>`;
        }
      }
    };
    
    if (recoveryEnabledVar !== undefined) {
      // Use window variable if available
      showDeleteConfirmAsModal(ids, recoveryEnabledVar);
    } else {
      // Fetch from backend if not available
      ajax('heirgapr_get_limits').then(res => {
        if (res.success && res.data) {
          const recoveryEnabled = res.data.enableImageRecovery ?? true;
          showDeleteConfirmAsModal(ids, recoveryEnabled);
        } else {
          showDeleteConfirmAsModal(ids, true);
        }
      }).catch(() => {
        showDeleteConfirmAsModal(ids, true);
      });
    }
    
    function showDeleteConfirmAsModal(ids, recoveryEnabled) {
      const message = buildMessage(recoveryEnabled);
      showConfirmModal(
        'Delete Images',
        message,
        () => {
          performBulkAction('remove', ids);
        },
        'Delete',
        'Cancel',
        'btn-danger'
      );
    }
  }

  function handleBulkRestore() {
    if (selectedImageIds.size === 0) return;
    
    const ids = Array.from(selectedImageIds);
    
    const message = `<p>Restore <strong>${ids.length}</strong> image${ids.length !== 1 ? 's' : ''} from trash?</p><p style="margin-top:12px;"><strong>✓ These images will be restored to your gallery.</strong></p>`;
    
    showConfirmModal(
      'Restore Images',
      message,
      () => {
        performBulkAction('restore', ids);
      },
      'Restore',
      'Cancel',
      'btn-primary'  // Use primary button style, not danger
    );
  }

  function handleBulkClearMetadata() {
    if (selectedImageIds.size === 0) return;
    
    showUnifiedBulkModal({
      title: '⚠️ Clear All Metadata',
      actionType: 'clear-metadata',
      validationAction: null, // No validation needed for this action
      renderContent: (container) => {
        const html = `
          <p style="margin-bottom:16px; color:#d32f2f; font-weight:500;">This will remove all photo metadata (tags, dates, locations, etc.) from selected images.</p>
          <div style="background:#f1f8e9; padding:12px; border-radius:4px; border-left:3px solid #558b2f;">
            <strong style="color:#33691e;">System data will be preserved:</strong>
            <p style="margin:8px 0 0 0; color:#555; font-size:13px;">Original images and thumbnails will remain intact</p>
          </div>
        `;
        container.innerHTML = html;
      },
      getPayload: () => {
        return {};
      },
      getSummary: () => {
        return `Clear all metadata from ${selectedImageIds.size} image${selectedImageIds.size !== 1 ? 's' : ''}`;
      }
    });
  }

  async function handleBulkMetadataAction(actionType) {
    if (selectedImageIds.size === 0) return;
    
    // For date actions, ensure fullDatesEnabled is loaded before showing modal
    if (actionType === 'date') {
      await loadAndCheckFullDatesEnabled();
    }
    
    let selectedPeople = [];
    let selectedAlbums = [];
    let selectedLocation = '';
    let selectedDate = '';
    
    if (actionType === 'people') {
      showUnifiedBulkModal({
        title: '👤 Manage People',
        actionType: 'set-people',
        validationAction: 'heirgapr_validate_bulk_people',
        modes: ['set', 'add'],  // Allow both Set and Add modes, default is 'add'
        defaultMode: 'add',
        renderContent: (container, mode) => {
          const html = `
            <p style="margin-bottom:8px; color:#666; font-size:13px; margin-top:0;">Set people tags for these images.</p>
            <input id="heirgapr-bulk-people-search" type="text" placeholder="Search..." style="width:100%; padding:6px; margin-bottom:8px; border:1px solid #ddd; border-radius:4px; font-size:13px;" />
            <div id="heirgapr-bulk-people-list" style="max-height:320px; overflow-y:auto; border:1px solid #ddd; border-radius:6px; background:white; display:grid; grid-template-columns:1fr 1fr; gap:0;"></div>
          `;
          container.innerHTML = html;
          
          selectedPeople = [];
          const searchInput = document.getElementById('heirgapr-bulk-people-search');
          const listDiv = document.getElementById('heirgapr-bulk-people-list');
          let allPeople = [];
          
          function renderList(items) {
            listDiv.innerHTML = '';
            if (items.length === 0) {
              listDiv.innerHTML = '<p style="color:#999; padding:8px; text-align:center; font-size:12px; grid-column:1/-1;">No people found</p>';
              return;
            }
            items.forEach((person, index) => {
              const label = document.createElement('label');
              const isLastOdd = index === items.length - 1;
              const isEvenCol = (index + 1) % 2 === 0;
              let borderStyle = 'border-right:1px solid #f0f0f0; border-bottom:1px solid #f0f0f0;';
              if (isEvenCol) borderStyle = 'border-bottom:1px solid #f0f0f0;';
              if (isLastOdd && !isEvenCol && index >= items.length - 2) borderStyle = '';
              label.style.cssText = `display:flex; align-items:center; padding:8px 10px; cursor:pointer; font-size:13px; word-break:break-word; user-select:none; transition:background-color 0.15s ease; ${borderStyle}`;
              const isSelected = selectedPeople.includes(person.name);
              label.innerHTML = `
                <input type="checkbox" ${isSelected ? 'checked' : ''} style="margin-right:6px; cursor:pointer; flex-shrink:0; width:16px; height:16px; accent-color:#0d6efd;" />
                <span style="flex:1; color:#333;">${person.name}</span>
              `;
              label.addEventListener('mouseenter', () => label.style.backgroundColor = '#f8f9fa');
              label.addEventListener('mouseleave', () => label.style.backgroundColor = '');
              const checkbox = label.querySelector('input');
              checkbox.addEventListener('change', () => {
                if (checkbox.checked) {
                  if (!selectedPeople.includes(person.name)) selectedPeople.push(person.name);
                } else {
                  selectedPeople = selectedPeople.filter(p => p !== person.name);
                }
              });
              listDiv.appendChild(label);
            });
          }
          
          // Load all people
          ajax('heirgapr_search_people', { search: '' }).then(res => {
            if (res.success && res.data.people) {
              allPeople = res.data.people;
              renderList(allPeople);
            }
          });
          
          // Search filter
          searchInput.addEventListener('input', () => {
            const query = searchInput.value.toLowerCase();
            const filtered = allPeople.filter(p => p.name.toLowerCase().includes(query));
            renderList(filtered);
          });
          
          searchInput.focus();
          
        },
        getPayload: () => {
          return { people: JSON.stringify(selectedPeople) };
        },
        getSummary: (payload, mode) => {
          const people = JSON.parse(payload.people);
          const modeText = mode === 'add' ? 'Add' : 'Set';
          if (people.length === 0) {
            if (mode === 'set') {
              return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>No people selected - all people will be removed</strong></p>`;
            } else {
              return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>No people selected - no changes will be made</strong></p>`;
            }
          }
          const action = mode === 'add' ? 'will be added to' : 'will replace all people in';
          return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>${people.join(', ')}</strong> ${action} these images</p>`;
        }
      });
      return;
    }
    
    if (actionType === 'albums') {
      showUnifiedBulkModal({
        title: '📸 Manage Albums',
        actionType: 'set-albums',
        validationAction: 'heirgapr_validate_bulk_albums',
        modes: ['set', 'add'],  // Allow both Set and Add modes, default is 'add'
        defaultMode: 'add',
        renderContent: (container, mode) => {
          const html = `
            <p style="margin-bottom:8px; color:#666; font-size:13px; margin-top:0;">Set albums for these images.</p>
            <input id="heirgapr-bulk-albums-search" type="text" placeholder="Search..." style="width:100%; padding:6px; margin-bottom:8px; border:1px solid #ddd; border-radius:4px; font-size:13px;" />
            <div id="heirgapr-bulk-albums-list" style="max-height:320px; overflow-y:auto; border:1px solid #ddd; border-radius:6px; background:white; display:grid; grid-template-columns:1fr 1fr; gap:0;"></div>
          `;
          container.innerHTML = html;
          
          selectedAlbums = [];
          const searchInput = document.getElementById('heirgapr-bulk-albums-search');
          const listDiv = document.getElementById('heirgapr-bulk-albums-list');
          let allAlbums = [];
          
          function renderList(items) {
            listDiv.innerHTML = '';
            if (items.length === 0) {
              listDiv.innerHTML = '<p style="color:#999; padding:8px; text-align:center; font-size:12px; grid-column:1/-1;">No albums found</p>';
              return;
            }
            items.forEach((album, index) => {
              const label = document.createElement('label');
              const isLastOdd = index === items.length - 1;
              const isEvenCol = (index + 1) % 2 === 0;
              let borderStyle = 'border-right:1px solid #f0f0f0; border-bottom:1px solid #f0f0f0;';
              if (isEvenCol) borderStyle = 'border-bottom:1px solid #f0f0f0;';
              if (isLastOdd && !isEvenCol && index >= items.length - 2) borderStyle = '';
              label.style.cssText = `display:flex; align-items:center; padding:8px 10px; cursor:pointer; font-size:13px; word-break:break-word; user-select:none; transition:background-color 0.15s ease; ${borderStyle}`;
              const isSelected = selectedAlbums.includes(album.name);
              label.innerHTML = `
                <input type="checkbox" ${isSelected ? 'checked' : ''} style="margin-right:6px; cursor:pointer; flex-shrink:0; width:16px; height:16px; accent-color:#0d6efd;" />
                <span style="flex:1; color:#333;">${album.name}</span>
              `;
              label.addEventListener('mouseenter', () => label.style.backgroundColor = '#f8f9fa');
              label.addEventListener('mouseleave', () => label.style.backgroundColor = '');
              const checkbox = label.querySelector('input');
              checkbox.addEventListener('change', () => {
                if (checkbox.checked) {
                  if (!selectedAlbums.includes(album.name)) selectedAlbums.push(album.name);
                } else {
                  selectedAlbums = selectedAlbums.filter(a => a !== album.name);
                }
              });
              listDiv.appendChild(label);
            });
          }
          
          // Load all albums
          ajax('heirgapr_search_albums', { search: '' }).then(res => {
            if (res.success && res.data.albums) {
              allAlbums = res.data.albums;
              renderList(allAlbums);
            }
          });
          
          // Search filter
          searchInput.addEventListener('input', () => {
            const query = searchInput.value.toLowerCase();
            const filtered = allAlbums.filter(a => a.name.toLowerCase().includes(query));
            renderList(filtered);
          });
          
          searchInput.focus();
        },
        getPayload: () => {
          return { albums: JSON.stringify(selectedAlbums) };
        },
        getSummary: (payload, mode) => {
          const albums = JSON.parse(payload.albums);
          if (albums.length === 0) {
            if (mode === 'set') {
              return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>No albums selected - all albums will be removed</strong></p>`;
            } else {
              return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>No albums selected - no changes will be made</strong></p>`;
            }
          }
          const action = mode === 'add' ? 'will be added to' : 'will replace all albums in';
          return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>${albums.join(', ')}</strong> ${action} these images</p>`;
        }
      });
      return;
    }
    
    if (actionType === 'location') {
      showUnifiedBulkModal({
        title: '📍 Set Location',
        actionType: 'set-location',
        validationAction: 'heirgapr_validate_bulk_location',
        renderContent: (container) => {
          const html = `
            <p style="margin-bottom:16px; color:#666;">Set location for selected images.</p>
            <input id="heirgapr-bulk-location-input" type="text" class="form-control" placeholder="Enter location (e.g., 'Grandma\'s House')" style="margin-bottom:8px;" />
            <div id="heirgapr-bulk-location-suggestions" style="font-size:13px; color:#666; max-height:150px; overflow-y:auto;"></div>
          `;
          container.innerHTML = html;
          
          const input = document.getElementById('heirgapr-bulk-location-input');
          const suggestionsDiv = document.getElementById('heirgapr-bulk-location-suggestions');
          selectedLocation = '';
          
          input.addEventListener('input', () => {
            const value = input.value.trim();
            selectedLocation = value;
            if (value.length < 1) { suggestionsDiv.innerHTML = ''; return; }
            
            ajax('heirgapr_get_locations', { search: value }).then(res => {
              if (res.success && res.data.locations && res.data.locations.length > 0) {
                suggestionsDiv.innerHTML = res.data.locations.map(loc => 
                  `<div style="padding:6px; cursor:pointer; border-bottom:1px solid #eee;" onclick="document.getElementById('heirgapr-bulk-location-input').value = '${loc.replace(/'/g, "\\'")}'; selectedLocation = '${loc.replace(/'/g, "\\'")}'; this.parentElement.innerHTML = '';">${loc}</div>`
                ).join('');
              }
            });
          });
          
          input.focus();
        },
        getPayload: () => {
          const value = document.getElementById('heirgapr-bulk-location-input')?.value?.trim();
          if (!value) return null;
          selectedLocation = value;
          return { location: value };
        },
        getSummary: (payload) => {
          return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>${payload.location}</strong></p>`;
        }
      });
      return;
    }
    
    if (actionType === 'date') {
      let dateMode = 'year'; // Share scope between renderContent and getPayload
      
      showUnifiedBulkModal({
        title: '📅 Set Date',
        actionType: 'set-date',
        validationAction: 'heirgapr_validate_bulk_date',
        renderContent: (container) => {
          selectedDate = '';
          
          // Always show radio buttons to choose between year-only and full date
          const html = `
            <p style="margin-bottom:16px; color:#666;">Set date for selected images.</p>
            <div style="margin-bottom:20px; padding:12px; background:#f8f9fa; border-radius:4px; border-left:3px solid #0d6efd;">
              <div style="margin-bottom:12px;">
                <label style="display:flex; align-items:center; cursor:pointer; margin-bottom:0;">
                  <input type="radio" name="heirgapr-bulk-date-mode" value="year" checked style="margin-right:8px; cursor:pointer;" />
                  <span style="font-weight:500;">Year Only</span>
                </label>
              </div>
              <div>
                <label style="display:flex; align-items:center; cursor:pointer; margin-bottom:0;">
                  <input type="radio" name="heirgapr-bulk-date-mode" value="full" style="margin-right:8px; cursor:pointer;" />
                  <span style="font-weight:500;">Full Date (Month & Day)</span>
                </label>
              </div>
            </div>
            <div id="heirgapr-bulk-date-mode-year" class="form-group" style="display:block;">
              <label for="heirgapr-bulk-date-year-input">Year</label>
              <input id="heirgapr-bulk-date-year-input" type="text" placeholder="YYYY" maxlength="4" />
            </div>
            <div id="heirgapr-bulk-date-mode-full" class="form-group" style="display:none;">
              <label for="heirgapr-bulk-date-full-input">Date</label>
              <input id="heirgapr-bulk-date-full-input" type="date" />
            </div>
          `;
          container.innerHTML = html;
          
          // Radio button handling
          const radios = container.querySelectorAll('input[name="heirgapr-bulk-date-mode"]');
          const modeYearDiv = document.getElementById('heirgapr-bulk-date-mode-year');
          const modeFullDiv = document.getElementById('heirgapr-bulk-date-mode-full');
          const yearInput = document.getElementById('heirgapr-bulk-date-year-input');
          const fullInput = document.getElementById('heirgapr-bulk-date-full-input');
          
          radios.forEach(radio => {
            radio.addEventListener('change', (e) => {
              dateMode = e.target.value;
              if (dateMode === 'year') {
                modeYearDiv.style.display = 'block';
                modeFullDiv.style.display = 'none';
                selectedDate = '';
                yearInput.value = '';
                yearInput.focus();
              } else {
                modeYearDiv.style.display = 'none';
                modeFullDiv.style.display = 'block';
                selectedDate = '';
                fullInput.value = '';
                fullInput.focus();
              }
            });
          });
          
          // Input handlers
          yearInput.addEventListener('input', () => {
            selectedDate = yearInput.value;
          });
          yearInput.addEventListener('change', () => {
            selectedDate = yearInput.value;
          });
          
          fullInput.addEventListener('input', () => {
            selectedDate = fullInput.value;
          });
          fullInput.addEventListener('change', () => {
            selectedDate = fullInput.value;
          });
          
          yearInput.focus();
        },
        getPayload: () => {
          // Get current value - read directly from inputs as fallback
          let currentValue = selectedDate;
          
          if (dateMode === 'full') {
            const fullInput = document.getElementById('heirgapr-bulk-date-full-input');
            if (fullInput && fullInput.value) {
              currentValue = fullInput.value;
            }
          } else {
            const yearInput = document.getElementById('heirgapr-bulk-date-year-input');
            if (yearInput && yearInput.value) {
              currentValue = yearInput.value;
            }
          }
          
          if (!currentValue) return null;
          
          // Validate format
          if (dateMode === 'full') {
            // Full date format: YYYY-MM-DD
            if (!/^\d{4}-\d{2}-\d{2}$/.test(currentValue)) {
              alert('Please enter a valid full date (YYYY-MM-DD)');
              return null;
            }
          } else {
            // Year only format: YYYY
            if (!/^\d{4}$/.test(currentValue)) {
              alert('Please enter a valid year (YYYY)');
              return null;
            }
          }
          
          return { date: currentValue };
        },
        getSummary: (payload) => {
          const dateStr = payload.date;
          const isFull = /^\d{4}-\d{2}-\d{2}$/.test(dateStr);
          const label = isFull ? 'Full Date' : 'Year';
          return `<p style="margin-top:12px; padding:12px; background:#f0f9ff; border-left:4px solid #0369a1; border-radius:4px;"><strong>${label}: ${dateStr}</strong></p>`;
        }
      });
      return;
    }
  }

  function refreshCurrentPage() {
    // Close any open image detail modal to prevent stale data display
    const modal = document.getElementById('heirgapr-modal');
    if (modal) {
      if ('inert' in modal) {
        modal.inert = true;
      }
      modal.setAttribute('aria-hidden', 'true');
    }
    
    // Refresh the gallery to show updated metadata
    // This reloads the entire gallery starting from page 1
    load(true);
    
    // Also refresh the filter dropdowns so counts are updated
    refreshFilterDropdowns();
  }

  function performBulkAction(actionType, imageIds, metadata = {}) {
    const payload = {
      action_type: actionType,
      image_ids: JSON.stringify(imageIds)
    };
    
    // For delete operations, pass whether we're in trash mode (hard delete) or normal mode (soft delete)
    if (actionType === 'remove') {
      payload.is_trash_mode = isSoftDeleted ? '1' : '0';
    }
    
    // Handle metadata - values may be already stringified from getPayload() or arrays
    if (metadata.people) {
      // getPayload() returns already-stringified data
      payload.people = typeof metadata.people === 'string' ? metadata.people : JSON.stringify(metadata.people);
    }
    if (metadata.albums) {
      // getPayload() returns already-stringified data
      payload.albums = typeof metadata.albums === 'string' ? metadata.albums : JSON.stringify(metadata.albums);
    }
    if (metadata.location) {
      payload.location = metadata.location;
    }
    if (metadata.date) {
      payload.date = metadata.date;
    }
    if (metadata.fields) {
      // For clear-metadata action, pass which fields to clear
      payload.fields = metadata.fields;
    }
    
    // For staleness-sensitive operations (all metadata updates), build timestamps map from itemsById
    if (actionType === 'set-people' || actionType === 'set-albums' || actionType === 'add-people' || actionType === 'add-albums' || actionType === 'set-location' || actionType === 'set-date' || actionType === 'clear-metadata') {
      const timestamps = {};
      imageIds.forEach(id => {
        const item = itemsById.get(String(id));
        if (item && item.post_modified) {
          timestamps[id] = item.post_modified;
        }
      });
      payload.timestamps = JSON.stringify(timestamps);
    }
    
    ajax('heirgapr_bulk_image_action', payload)
    .then(data => {
      if (handleAjaxError(data)) return;

      if (data.success) {
        const result = data.data;
        let message = '';
        if (actionType === 'remove') {
          message = `${result.success} image${result.success !== 1 ? 's' : ''} deleted`;
        } else if (actionType === 'restore') {
          message = `${result.success} image${result.success !== 1 ? 's' : ''} restored`;
        } else if (actionType === 'set-people') {
          message = `People set for ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else if (actionType === 'add-people') {
          message = `People added to ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else if (actionType === 'set-albums') {
          message = `Albums set for ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else if (actionType === 'add-albums') {
          message = `Albums added to ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else if (actionType === 'set-location') {
          message = `Location set for ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else if (actionType === 'set-date') {
          message = `Date set for ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else if (actionType === 'clear-metadata') {
          message = `Metadata cleared for ${result.success} image${result.success !== 1 ? 's' : ''}`;
        } else {
          message = `${result.success} image${result.success !== 1 ? 's' : ''} updated`;
        }
        
        // Build detailed error summary for failures
        if (result.failed > 0 && result.errors && result.errors.length > 0) {
          // Group errors by type
          const errorsByType = {};
          result.errors.forEach(err => {
            const type = err.type || 'unknown';
            if (!errorsByType [type]) {
              errorsByType[type] = [];
            }
            errorsByType[type].push(err.error);
          });
          
          // Build error message
          const errorMessages = Object.entries(errorsByType).map(([type, errors]) => {
            const count = errors.length;
            const pluralS = count !== 1 ? 's' : '';
            const pluralWas = count !== 1 ? 'were' : 'was';
            if (type === 'stale') return `${count} image${pluralS} ${pluralWas} modified (conflict)`;
            if (type === 'deleted') return `${count} image${pluralS} ${pluralWas} already deleted`;
            if (type === 'not_found') return `${count} image${pluralS} not found`;
            return `${count} ${type}`;
          });
          
          message += ` (⚠️ ${result.failed} skipped: ${errorMessages.join(', ')})`;
        } else if (result.failed > 0) {
          message += ` (${result.failed} failed)`;
        }
        
        showToast(
          message,
          result.failed > 0 ? 'warning' : 'success'
        );

        // Reload gallery
        clearBulkSelection();
        
        // For delete operations, reset to page 1 (load(true))
        // For restore operations, also reset and update deleted count
        // For metadata updates, refresh current page to show updated data
        if (actionType === 'remove') {
          // Close any open modal (might be showing a deleted image)
          const modal = document.getElementById('heirgapr-modal');
          if (modal) {
            if ('inert' in modal) {
              modal.inert = true;
            }
            modal.setAttribute('aria-hidden', 'true');
          }
          
          // Refresh the deleted count in trash toggle
          ajax('heirgapr_get_deleted_count', {})
          .then(res => {
            if (res.success) {
              deletedImageCount = res.data.deleted_count || 0;
              const countText = document.getElementById('heirgapr-deleted-count-text');
              if (countText) {
                countText.textContent = `Trash (${deletedImageCount})`;
              }
            }
          })
          .catch(err => {
          // Silently handle error
        });
          
          // Reload gallery with page 1 and wait for it to complete
          load(true).then(() => {
            // Force counter update after load completes
            updateImageCounter();
            refreshFilterDropdowns();
          });
        } else if (actionType === 'restore') {
          // Close any open modal (might be showing a deleted image)
          const modal = document.getElementById('heirgapr-modal');
          if (modal) {
            if ('inert' in modal) {
              modal.inert = true;
            }
            modal.setAttribute('aria-hidden', 'true');
          }
          
          // Refresh the deleted count in trash toggle
          ajax('heirgapr_get_deleted_count', {})
          .then(res => {
            if (res.success) {
              deletedImageCount = res.data.deleted_count || 0;
              const countText = document.getElementById('heirgapr-deleted-count-text');
              if (countText) {
                countText.textContent = `Trash (${deletedImageCount})`;
              }
            }
          })
          .catch(err => {
          // Silently handle error
        });
          
          // Reload gallery and ensure counter updates
          load(true).then(() => {
            updateImageCounter();
            refreshFilterDropdowns();
          });
        } else {
          refreshCurrentPage();
        }
      } else if (data.data && data.data.upgrade_url) {
        // Limit exceeded - show upgrade prompt
        showToast(`${data.data.message} <a href="${data.data.upgrade_url}" style="color:white;text-decoration:underline;" target="_blank" rel="noopener noreferrer">Upgrade to Pro</a>`, 'error');
      }
    })
    .catch(err => {

      showToast(heirgaprDashboard.i18n.errorPerformingBulkAction, 'error');
    });
  }

  /**
   * Unified bulk action modal with state machine (edit → validate → confirm)
   * config = {
   *   title: "👤 Manage People",
   *   imageCount: 60,
   *   actionType: "set-people",
   *   validationAction: "heirgapr_validate_bulk_people",
   *   renderContent: function(container, state, data) { },
   *   getPayload: function() { return {}; },
   *   getSummary: function(payload) { return "<p>...</p>"; },
   * }
   */
  function showUnifiedBulkModal(config) {
    if (selectedImageIds.size === 0) return;
    
    const imageCount = selectedImageIds.size;
    let currentState = 'edit'; // 'edit' or 'confirm'
    let pendingPayload = null;
    let validationError = null;
    let selectedMode = config.defaultMode || (config.modes ? config.modes[0] : 'set');
    
    // Remove existing modal if any
    const existingModal = document.getElementById('heirgapr-bulk-action-modal-wrapper');
    if (existingModal) existingModal.remove();
    
    const modalHtml = `
      <div id="heirgapr-bulk-action-modal-wrapper" class="heirloom-ui modal-wrapper">
        <div class="modal-dialog">
          <div class="modal-content">
            <div class="modal-header">
              <h5 class="modal-title">${config.title}</h5>
              <button type="button" class="modal-close" id="heirgapr-bulk-action-close">×</button>
            </div>
            <div class="modal-body">
              <div id="heirgapr-bulk-action-content"></div>
            </div>
            <div id="heirgapr-bulk-action-footer" class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" id="heirgapr-bulk-action-cancel">Cancel</button>
              <button type="button" class="btn btn-primary" id="heirgapr-bulk-action-primary">Update</button>
            </div>
          </div>
        </div>
      </div>
    `;
    
    document.body.insertAdjacentHTML('beforeend', modalHtml);
    const wrapper = document.getElementById('heirgapr-bulk-action-modal-wrapper');
    const contentDiv = document.getElementById('heirgapr-bulk-action-content');
    const footerDiv = document.getElementById('heirgapr-bulk-action-footer');
    const primaryBtn = document.getElementById('heirgapr-bulk-action-primary');
    const secondaryBtn = document.getElementById('heirgapr-bulk-action-cancel');
    
    const closeModal = () => {
      wrapper.remove();
      document.removeEventListener('keydown', handleEsc);
      
      // RECOVERY: After modal closes, restore bulk UI if needed
      setTimeout(() => {
        if (selectedImageIds.size > 0) {
          updateBulkBar();
          updateImageCounter();
        }
      }, 50);
    };
    
    const transitionToConfirm = (payload) => {
      currentState = 'confirm';
      pendingPayload = payload;
      
      // Update content to show summary
      contentDiv.innerHTML = `
        <p style="margin-bottom:16px; color:#666;">
          ${imageCount === 1 ? 'Apply to <strong>1</strong> image:' : `Apply to <strong>${imageCount}</strong> images:`}
        </p>
        ${config.getSummary(payload, selectedMode)}
      `;
      
      // Update buttons
      primaryBtn.textContent = 'Confirm';
      secondaryBtn.textContent = 'Back to Edit';
      primaryBtn.onclick = executeAction;
      secondaryBtn.onclick = () => {
        transitionToEdit();
      };
    };
    
    const transitionToEdit = () => {
      currentState = 'edit';
      pendingPayload = null;
      validationError = null;
      
      // Re-render content
      contentDiv.innerHTML = '';
      
      // Render the actual content first
      config.renderContent(contentDiv, selectedMode);
      
      // Add mode selection UI if modes are available (AFTER content to avoid being overwritten)
      if (config.modes && config.modes.length > 0) {
        // Get action type to determine context
        const action = config.actionType;
        const isAlbums = action.includes('album');
        const isPeople = action.includes('people');
        
        const setLabel = isAlbums ? 'Replace all albums' : isPeople ? 'Replace all people' : 'Replace all';
        const addLabel = isAlbums ? 'Add to existing' : isPeople ? 'Add to existing' : 'Add to existing';
        
        const modeHtml = `
          <div class="heirgapr-bulk-mode-selector">
            <label class="heirgapr-bulk-mode-selector-label">Mode:</label>
            <div class="heirgapr-bulk-mode-options">
              ${config.modes.map(mode => `
                <label class="heirgapr-bulk-mode-option">
                  <input type="radio" name="bulk-mode" value="${mode}" ${selectedMode === mode ? 'checked' : ''} />
                  <span>${mode === 'set' ? setLabel : addLabel}</span>
                </label>
              `).join('')}
            </div>
          </div>
        `;
        contentDiv.insertAdjacentHTML('afterbegin', modeHtml);
        
        // Add event listeners for mode selection
        document.querySelectorAll('input[name="bulk-mode"]').forEach(radio => {
          radio.addEventListener('change', (e) => {
            selectedMode = e.target.value;
          });
        });
      }
      
      // Reset buttons
      primaryBtn.textContent = 'Update';
      secondaryBtn.textContent = 'Cancel';
      primaryBtn.onclick = validateAndTransition;
      secondaryBtn.onclick = closeModal;
    };
    
    const validateAndTransition = () => {
      const payload = config.getPayload();
      if (!payload) {
        showToast(heirgaprDashboard.i18n.requiredFields, 'warning');
        return;
      }
      
      // Show loading state
      primaryBtn.disabled = true;
      primaryBtn.textContent = 'Validating...';
      validationError = null;
      
      // Skip validation if no validation action is defined
      if (!config.validationAction) {
        primaryBtn.disabled = false;
        transitionToConfirm(payload);
        return;
      }
      
      // Call validation endpoint
      ajax(config.validationAction, payload)
        .then(data => {
          primaryBtn.disabled = false;
          
          if (handleAjaxError(data)) {
            closeModal();
            return;
          }
          
          if (data.success) {
            // Validation passed - transition to confirm
            transitionToConfirm(payload);
          } else {
            // Validation failed - show error inline, stay in edit mode
            validationError = data.data?.message || 'Validation failed';
            
            if (data.data && data.data.upgrade_url) {
              // Limit reached - show limit modal
              closeModal();
              showLimitReachedModal(config.actionType.split('-')[1], {
                customMessage: validationError,
                upgradeUrl: data.data.upgrade_url,
                onBack: () => {
                  setTimeout(() => showUnifiedBulkModal(config), 300);
                }
              });
            } else {
              // Generic validation error - show inline
              const errorHtml = `
                <div style="padding:12px; background:#fee2e2; border:1px solid #fca5a5; border-radius:4px; color:#991b1b; margin-bottom:16px;">
                  ⚠️ ${validationError}
                </div>
              `;
              contentDiv.insertAdjacentHTML('afterbegin', errorHtml);
              primaryBtn.textContent = 'Update';
            }
          }
        })
        .catch(err => {
          primaryBtn.disabled = false;
          primaryBtn.textContent = 'Update';

          showToast('Error validating', 'error');
        });
    };
    
    const executeAction = () => {
      closeModal();
      // Adjust actionType based on selected mode
      let finalActionType = config.actionType;
      if (selectedMode === 'add' && config.actionType.startsWith('set-')) {
        // Convert 'set-albums' to 'add-albums', 'set-people' to 'add-people', etc.
        finalActionType = config.actionType.replace('set-', 'add-');
      }
      performBulkAction(finalActionType, Array.from(selectedImageIds), pendingPayload);
    };
    
    // Initial setup - render edit mode
    transitionToEdit();
    
    // Button handlers
    document.getElementById('heirgapr-bulk-action-close').onclick = closeModal;
    primaryBtn.onclick = validateAndTransition;
    secondaryBtn.onclick = closeModal;
    
    // Backdrop click
    wrapper.onclick = (e) => {
      if (e.target === wrapper) {
        closeModal();
      }
    };
    
    // ESC key
    const handleEsc = (e) => {
      if (e.key === 'Escape') {
        closeModal();
      }
    };
    document.addEventListener('keydown', handleEsc);
    
    // Focus first input after modal opens
    setTimeout(() => {
      const firstInput = contentDiv.querySelector('input, textarea, select');
      if (firstInput) firstInput.focus();
    }, 100);
  }

  // All bulk action modals now handled by showUnifiedBulkModal()

  // --- Cache for locations (populated on page load) ---
  let cachedLocations = [];

  // --- Load images into the gallery ---
  function load(reset = false) {
    if (reset) {
      page = 1;
      hasMore = true;
      itemsById.clear();
      if (grid) grid.innerHTML = '';
      if (resultTitle) resultTitle.textContent = '';
    }
    if (!hasMore) return Promise.resolve();
    
    // Show spinner overlay
    let overlay = document.getElementById('heirgapr-gallery-spinner-overlay');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.id = 'heirgapr-gallery-spinner-overlay';
      overlay.className = 'heirgapr-gallery-spinner-overlay';
      overlay.innerHTML = '<div class="heirgapr-gallery-spinner"></div>';
      if (grid) grid.appendChild(overlay);
    }
    overlay.style.display = 'flex';
    
    if (moreBtn) {
      moreBtn.disabled = true;
      moreBtn.textContent = 'Loading...';
    }
    const params = {
      page,
      year: currentFilters.year,
      album: currentFilters.album,
      person: currentFilters.person,
      loc: currentFilters.loc,
      collection: currentFilters.collection,
      caption: currentFilters.caption,
      sort: currentSort,
      isSoftDeleted: isSoftDeleted
    };

    
    // Include share hash if this is a public share link
    if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareHashFull) {
      params.hash = window.HEIRLOOM_LIMITS.shareHashFull;

    } else if (window.location.search) {
      // Fallback: try to extract from query string in case it's still there
      const urlParams = new URLSearchParams(window.location.search);
      const hashParam = urlParams.get('heirloom_hash');
      if (hashParam) {
        params.hash = hashParam;

      }
    }
    
    // Return the promise so callers can wait for load to complete
    return ajax('heirgapr_get_gallery', params).then(res => {
      const overlay = document.getElementById('heirgapr-gallery-spinner-overlay');
      if (overlay) overlay.style.display = 'none';
      
      // Handle 401 Unauthorized: show lock UI with login button
      if (res._status === 401) {
        if (grid) {
          grid.innerHTML = `
            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; min-height: 400px; text-align: center; width: 100%;">
              <div style="font-size: 64px; margin-bottom: 20px;">🔒</div>
              <h2 style="margin: 0 0 10px 0; color: #333;">This gallery is private</h2>
              <p style="margin: 0 0 20px 0; color: #666; font-size: 14px;">Please log in to view the gallery</p>
              <a href="/wp-login.php?redirect_to=${encodeURIComponent(window.location.href)}" class="button button-primary" style="padding: 10px 20px; text-decoration: none; display: inline-block;">Log In</a>
            </div>
          `;
        }
        // Hide entire results section
        const resultsSection = document.querySelector('.heirgapr-results');
        if (resultsSection) {
          resultsSection.style.display = 'none';
        }
        if (moreBtn) moreBtn.style.display = 'none';
        return;
      }
      
      // Handle 403 Forbidden: could be sharing paused, inactive, or expired
      if (res._status === 403) {
        const message = res.data?.message || 'Access denied';
        let icon = '🚫';
        let description = 'This share is temporarily unavailable. Please try again later.';
        
        if (message.includes('paused')) {
          icon = '⏸️';
          description = 'Sharing is temporarily paused. Please try again later.';
        } else if (message.includes('expired')) {
          icon = '📅';
          description = 'This share link has expired and is no longer accessible.';
        } else if (message.includes('Invalid') || message.includes('inactive')) {
          icon = '❌';
          description = 'This share is no longer available.'
        }
        
        if (grid) {
          grid.innerHTML = `
            <div class="heirgapr-gallery-error">
              <div class="heirgapr-gallery-error-icon">${icon}</div>
              <h2 class="heirgapr-gallery-error-title">${message}</h2>
              <p class="heirgapr-gallery-error-description">${description}</p>
            </div>
          `;
        }
        
        // Hide entire results section (counter, sort, size controls)
        const resultsSection = document.querySelector('.heirgapr-results');
        if (resultsSection) {
          resultsSection.style.display = 'none';
        }
        
        if (moreBtn) moreBtn.style.display = 'none';

        return;
      }
      
      if (!res.success) {
        if (resultTitle) resultTitle.textContent = 'Error loading gallery';
        if (moreBtn) moreBtn.textContent = 'Load more';

        return;
      }
      
      // Track share view if this is a public share
      if (params.hash) {
        ajax('heirgapr_add_share_view', { hash: params.hash }).catch(err => {
          // Silently fail - this is analytics only, don't interrupt user experience
          console.log('Failed to track share view:', err);
        });
      }
      
      // Always extract and store total count from response
      const totalCount = res.data.total_count || 0;
      totalImageCount = totalCount;

      if (resultTitle) {
        resultTitle.textContent = totalCount === 1 ? '1 result found' : `${totalCount} results found`;
      }
      if (res.data.items && res.data.items.length > 0) {
        res.data.items.forEach(it => {
          itemsById.set(it.id, it);
          if (grid) grid.appendChild(renderTile(it));
        });
      } else {

      }
      
      // Update image counter - ALWAYS do this after totalImageCount is set
      updateImageCounter();
      
      // Update debug indicator when new images load
      updateDebugIndicator();
      
      // Cache locations on first page load for the location cloud
      if (page === 1 && res.data.filters && res.data.filters.locations) {
        cachedLocations = res.data.filters.locations;
        // Initialize the location cloud now that we have locations
        initializeLocationCloud();
      }
      
      hasMore = !!res.data.has_more;
      page += 1;
      if (moreBtn) {
        moreBtn.disabled = false;
        moreBtn.textContent = 'Load more';
        moreBtn.style.display = hasMore ? 'block' : 'none';
      }
      // Post-processing after loading tiles
      updateCaptionVisibility();
      
      // Render breadcrumbs after loading
      renderBreadcrumbs();
      
      // Update bulk action bar button states since new unselected images are now visible
      updateBulkBar();
    }).catch(() => {
      if (resultTitle) resultTitle.textContent = 'Network error';
      if (moreBtn) moreBtn.textContent = 'Load more';
    });
  }

  // --- Set up context heading for public album/person shares ---
  if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareType) {
    const contextHeading = document.getElementById('heirgapr-context-heading');
    const contextTitle = document.getElementById('heirgapr-context-title');
    
    if (contextHeading && contextTitle) {
      if (window.HEIRLOOM_LIMITS.shareType === 'album' && window.HEIRLOOM_LIMITS?.shareTargetName) {
        contextTitle.textContent = '📁 ' + window.HEIRLOOM_LIMITS.shareTargetName;
        contextHeading.classList.remove('heirgapr-hidden');
      } else if (window.HEIRLOOM_LIMITS.shareType === 'person' && window.HEIRLOOM_LIMITS?.shareTargetName) {
        contextTitle.textContent = '👤 ' + window.HEIRLOOM_LIMITS.shareTargetName;
        contextHeading.classList.remove('heirgapr-hidden');
      }
    }
  } else {

  }

  // --- Load full dates setting early so bulk actions can use it ---
  loadAndCheckFullDatesEnabled();

  // --- Load more button ---
  if (moreBtn) {
    moreBtn.addEventListener('click', () => load(false));
  }

  // --- Image size range input for grid columns (applies whenever visible) ---
  if (gridSizeSlider && grid) {
    function applyGridSize() {
      // Only apply slider-based grid sizing when .heirgapr-app width >= 768px
      // Below 768px, let CSS container queries control the grid
      const heirgaprApp = document.querySelector('.heirgapr-app');
      if (heirgaprApp && heirgaprApp.offsetWidth >= 768) {
        // Range input is active - apply the slider value
        const minSize = Math.max(parseInt(gridSizeSlider.value), Math.ceil(grid.offsetWidth / 10));
        grid.style.gridTemplateColumns = `repeat(auto-fill, minmax(${minSize}px, 1fr))`;
      } else {
        // Below 768px - clear inline style and let CSS container queries take over
        grid.style.gridTemplateColumns = '';
      }
      updateDebugIndicator(); // Update debug info after grid size changes
    }
    gridSizeSlider.addEventListener('input', applyGridSize);
    window.addEventListener('resize', applyGridSize);
    applyGridSize();
  }

  // --- Update debug indicator with grid info ---
  function updateDebugIndicator() {
    const modeText = document.getElementById('heirgapr-grid-mode-text');
    if (!modeText || !grid) return;
    
    // Get ACTUAL rendered column count from computed style
    const gridStyle = window.getComputedStyle(grid);
    const gridColumns = gridStyle.gridTemplateColumns;
    const columnCount = gridColumns.split(' ').length;
    
    // Update grid classes based on ACTUAL column count (6 or fewer = FEW, more = MANY)
    grid.classList.remove('heirgapr-grid-many', 'heirgapr-grid-few');
    if (columnCount <= 6) {
      grid.classList.add('heirgapr-grid-few');
    } else {
      grid.classList.add('heirgapr-grid-many');
    }
    
    const mode = columnCount <= 6 ? 'FEW' : 'MANY';
    const totalCount = grid.children.length;
    modeText.textContent = `${mode} MODE (${totalCount} images, ${columnCount} columns)`;
  }

  // --- Update screen mode indicator ---
  function updateScreenMode() {
    const modeIndicator = document.getElementById('heirgapr-show-screen-mode');
    if (!modeIndicator || !grid) return;
    
    // Get ACTUAL rendered column count
    const gridStyle = window.getComputedStyle(grid);
    const gridColumns = gridStyle.gridTemplateColumns;
    const columnCount = gridColumns.split(' ').length;
    
    // Large image mode: 6 or fewer columns OR screen width < 1024px
    const isLargeMode = columnCount <= 6 || window.innerWidth < 1024;
    
    // Update indicator text
    modeIndicator.textContent = isLargeMode ? 'Large Image Mode' : 'Small Image Mode';
    
    // Apply mode class to grid
    grid.classList.remove('heirgapr-grid-small-mode', 'heirgapr-grid-large-mode');
    if (isLargeMode) {
      grid.classList.add('heirgapr-grid-large-mode');
    } else {
      grid.classList.add('heirgapr-grid-small-mode');
    }
  }

  // --- Hide captions when image size is small ---
  function updateCaptionVisibility() {
    if (!gridSizeSlider) return;
    const hideCaptions = parseInt(gridSizeSlider.value) < 170; // adjust threshold as needed
    document.querySelectorAll('.heirgapr-tile-caption').forEach(caption => {
      caption.style.display = hideCaptions ? 'none' : '';
    });
    updateDebugIndicator(); // Update debug info when captions change
  }
  if (gridSizeSlider) {
    gridSizeSlider.addEventListener('input', () => {
      updateCaptionVisibility();
      updateScreenMode();
    });
    window.addEventListener('resize', () => {
      updateCaptionVisibility();
      updateScreenMode();
    });
    
    // Save slider position with debounce to avoid excessive AJAX calls
    let sliderSaveTimeout;
    gridSizeSlider.addEventListener('input', () => {
      clearTimeout(sliderSaveTimeout);
      sliderSaveTimeout = setTimeout(() => {
        saveGallerySliderPosition();
      }, 500); // Save 500ms after user stops moving slider
    });
  }
  // Initialize on load
  updateScreenMode();

  // --- Update image counter ---
  function updateImageCounter() {
    const counter = document.getElementById('heirgapr-image-counter');
    if (!counter) return;
    
    if (totalImageCount > 0) {
      // Count currently visible items in grid
      const visibleCount = grid ? grid.querySelectorAll('.heirgapr-tile').length : 0;
      const text = visibleCount === totalImageCount 
        ? totalImageCount + ' image' + (totalImageCount !== 1 ? 's' : '') + ' found'
        : `Showing ${visibleCount} of ${totalImageCount}`;
      
      counter.textContent = text;
      
      const selectedCount = selectedImageIds.size;
      
      // Enable/disable Select All Visible button
      // Disable if all VISIBLE images are selected
      const selectAllBtn = document.getElementById('heirgapr-select-all-visible-top');
      if (selectAllBtn) {
        selectAllBtn.disabled = selectedCount >= visibleCount && visibleCount > 0;
      }
      
      // Show/hide selection badge
      const badge = document.getElementById('heirgapr-selection-badge');
      const clearBtn = document.getElementById('heirgapr-clear-selection-top');
      if (badge) {
        if (selectedCount > 0) {
          badge.textContent = `${selectedCount} selected`;
          badge.style.display = 'block';
        } else {
          badge.style.display = 'none';
        }
      }
      
      // Enable/disable Clear button
      if (clearBtn) {
        clearBtn.disabled = selectedCount === 0;
      }
    } else if (totalImageCount === 0) {
      // Check if any filters are active
      const hasActiveFilters = currentFilters.year !== 'all' || 
                               currentFilters.album !== 'all' || 
                               currentFilters.person !== 'all' || 
                               currentFilters.loc.trim() !== '';
      
      // Show "no images" if totalImageCount is 0 and either filters are active OR we're beyond first page
      if (hasActiveFilters || page > 1) {
        counter.textContent = 'No images found. Update your search filters and try again.';
      }
      
      // Disable/enable control buttons when no images
      const selectAllBtn = document.getElementById('heirgapr-select-all-visible-top');
      const badge = document.getElementById('heirgapr-selection-badge');
      const clearBtn = document.getElementById('heirgapr-clear-selection-top');
      if (selectAllBtn) selectAllBtn.disabled = true;
      if (badge) badge.style.display = 'none';
      if (clearBtn) clearBtn.disabled = true;
    }
  }
  
  // Add click handlers for top results area buttons
  function initResultsAreaButtons() {
    const selectAllBtn = document.getElementById('heirgapr-select-all-visible-top');
    const clearBtn = document.getElementById('heirgapr-clear-selection-top');
    
    // Set initial disabled state based on selection count
    if (selectAllBtn) {
      selectAllBtn.disabled = selectedImageIds.size >= totalImageCount;
    }
    if (clearBtn) {
      clearBtn.disabled = selectedImageIds.size === 0;
    }
    
    if (selectAllBtn) {
      selectAllBtn.addEventListener('click', () => {
        if (!grid) return;
        const tiles = grid.querySelectorAll('.heirgapr-tile');
        tiles.forEach(tile => {
          const checkbox = tile.querySelector('.heirgapr-tile-checkbox');
          if (checkbox) {
            const imageId = parseInt(checkbox.dataset.imageId);
            if (imageId) {
              selectedImageIds.add(imageId);
              checkbox.checked = true;
              lastSelectedImageId = imageId; // Track for shift-click
            }
          }
        });
        updateBulkBar();
        updateImageCounter();
        showToast(`Selected ${tiles.length} visible image${tiles.length !== 1 ? 's' : ''}. Total: ${selectedImageIds.size}`, 'info');
      });
    }
    
    if (clearBtn) {
      clearBtn.addEventListener('click', clearBulkSelection);
    }
  }

  // --- Add click handler to each tile ---
  function refreshAllTiles() {
    if (!grid) return;
    const items = Array.from(itemsById.values());
    grid.innerHTML = '';
    items.forEach(item => {
      const tile = renderTile(item);
      tile.addEventListener('click', () => openModal(item.id));
      grid.appendChild(tile);
    });
  }

  function refreshFilterDropdowns() {
    // Skip for public shares - they see only the shared album, no need to refresh
    if (window.HEIRLOOM_LIMITS?.isPublicAccess) {

      return;
    }

    // Refresh year dropdown (pass current trash mode state)
    ajax('heirgapr_get_years', { show_deleted: isSoftDeleted }).then(res => {
      if (res.success && res.data && res.data.years && res.data.years.length > 0) {
        const yearDropdown = document.getElementById('heirgapr-year');
        if (yearDropdown) {
          yearDropdown.innerHTML = '<option value="all">All Years</option>';
          res.data.years.forEach(year => {
            const option = document.createElement('option');
            option.value = year;
            option.textContent = year === '-1' ? 'Unknown' : year;
            yearDropdown.appendChild(option);
          });
        }
      }
    }).catch(err => {
          // Silently handle error
        });

    // Refresh collection dropdown
    ajax('heirgapr_get_collections', {}).then(res => {
      if (res.success && res.data && res.data.collections && res.data.collections.length > 0) {
        const collectionDropdown = document.getElementById('heirgapr-collection');
        if (collectionDropdown) {
          collectionDropdown.innerHTML = '<option value="all">All Collections</option>';
          res.data.collections.forEach(collection => {
            const option = document.createElement('option');
            option.value = collection.ID;
            option.textContent = collection.name;
            collectionDropdown.appendChild(option);
          });
        }
      }
    }).catch(err => {
          // Silently handle error
        });

    // Refresh album dropdown (pass current trash mode state and include zero-engagement albums)
    ajax('heirgapr_get_albums', { show_deleted: isSoftDeleted, include_zero_engagement: true }).then(res => {
      if (res.success && res.data.albums) {
        const albumDropdown = document.getElementById('heirgapr-album');
        if (albumDropdown) {
          albumDropdown.innerHTML = '<option value="all">All Albums</option>';
          res.data.albums.forEach(album => {
            const option = document.createElement('option');
            option.value = album.id;
            option.textContent = album.name;
            albumDropdown.appendChild(option);
          });
        }
      }
    }).catch(err => {
          // Silently handle error
        });

    // Refresh person dropdown (pass current trash mode state)
    ajax('heirgapr_get_people', { show_deleted: isSoftDeleted }).then(res => {
      if (res.success && res.data.people) {
        const personDropdown = document.getElementById('heirgapr-person');
        if (personDropdown) {
          personDropdown.innerHTML = '<option value="all">All People</option>';
          res.data.people.forEach(person => {
            const option = document.createElement('option');
            option.value = person.id;
            option.textContent = person.name;
            personDropdown.appendChild(option);
          });
        }
        allPeopleOptions = res.data.people; // Keep for breadcrumb lookup
      }
    }).catch(err => {
          // Silently handle error
        });
  }

  // --- Populate filter dropdowns with years, albums, people ---
  function populateFilters() {
    refreshFilterDropdowns();
  }

  // Only initialize gallery if the gallery app element exists
  // (i.e., don't try to populate filters on the login prompt page)
  if (document.getElementById('heirgapr-app')) {
    populateFilters();
    initResultsAreaButtons(); // Initialize top results area buttons
    
    // ========================================
    // Helper function to clear all filters
    function clearAllFilters() {
      // Reset all filter values
      currentFilters.year = 'all';
      currentFilters.album = 'all';
      currentFilters.person = 'all';
      currentFilters.loc = '';
      currentFilters.collection = 'all';
      currentFilters.caption = '';
      
      // Reset filter UI
      const yearDropdown = document.getElementById('heirgapr-year');
      const albumDropdown = document.getElementById('heirgapr-album');
      const personDropdown = document.getElementById('heirgapr-person');
      const collectionDropdown = document.getElementById('heirgapr-collection');
      const locInput = document.getElementById('heirgapr-loc');
      const captionInput = document.getElementById('heirgapr-caption-filter');
      const breadcrumbPills = document.getElementById('heirgapr-breadcrumb-pills');
      
      if (yearDropdown) yearDropdown.value = 'all';
      if (albumDropdown) albumDropdown.value = 'all';
      if (personDropdown) personDropdown.value = 'all';
      if (collectionDropdown) collectionDropdown.value = 'all';
      if (locInput) locInput.value = '';
      if (captionInput) captionInput.value = '';
      if (breadcrumbPills) breadcrumbPills.innerHTML = '';
      
      // Re-render breadcrumbs to reflect cleared filters
      renderBreadcrumbs();
    }

    // TRASH MODE TOGGLE INITIALIZATION
    // ========================================
    function initTrashMode() {
      const trashToggleBtn = document.getElementById('heirgapr-trash-toggle');
      const trashBar = document.getElementById('heirgapr-trash-bar');
      const modeBar = document.getElementById('heirgapr-mode-bar');
      const modeToggleBack = document.getElementById('heirgapr-mode-toggle-back');
      const deletedCountText = document.getElementById('heirgapr-deleted-count-text');
      
      // Fetch deleted count on load (public endpoint, returns 0 for non-logged-in)
      ajax('heirgapr_get_deleted_count').then(res => {
        if (res.success) {
          deletedImageCount = res.data.deleted_count || 0;
          if (deletedCountText) {
            deletedCountText.textContent = `Trash (${deletedImageCount})`;
          }
        }
      }).catch(err => {
          // Silently handle error
        });
      
      // Toggle trash mode
      if (trashToggleBtn) {
        trashToggleBtn.addEventListener('click', () => {

          
          // Clear all filters first
          clearAllFilters();
          
          isSoftDeleted = true;
          page = 1;
          itemsById.clear();
          if (grid) grid.innerHTML = '';
          if (trashBar) trashBar.classList.add('heirgapr-hidden');
          if (modeBar) modeBar.classList.remove('heirgapr-hidden');
          
          // Hide share button in trash mode
          const shareBtn = document.getElementById('heirgapr-share');
          if (shareBtn) shareBtn.style.display = 'none';
          
          // Clear all selections when switching modes
          selectedImageIds.clear();
          updateBulkBar();
          
          // Hide Actions dropdown, show Restore button in trash mode
          const actionsDropdown = document.getElementById('heirgapr-bulk-actions-dropdown');
          const restoreBtn = document.getElementById('heirgapr-bulk-restore-btn');
          if (actionsDropdown) actionsDropdown.style.display = 'none';
          if (restoreBtn) restoreBtn.style.display = 'inline-block';
          
          // Refresh filter counts for trash mode
          refreshFilterDropdowns();
          
          load(true);
        });
        
        // Hover effect
        trashToggleBtn.addEventListener('mouseenter', () => {
          trashToggleBtn.style.backgroundColor = '#f3f4f6';
          trashToggleBtn.style.color = '#374151';
        });
        trashToggleBtn.addEventListener('mouseleave', () => {
          trashToggleBtn.style.backgroundColor = 'transparent';
          trashToggleBtn.style.color = '#6b7280';
        });
      }
      
      // Back button
      if (modeToggleBack) {
        modeToggleBack.addEventListener('click', () => {

          
          // Clear all filters first
          clearAllFilters();
          
          isSoftDeleted = false;
          page = 1;
          itemsById.clear();
          if (grid) grid.innerHTML = '';
          if (trashBar) trashBar.classList.remove('heirgapr-hidden');
          if (modeBar) modeBar.classList.add('heirgapr-hidden');
          
          // Show share button when exiting trash mode
          const shareBtn = document.getElementById('heirgapr-share');
          if (shareBtn) shareBtn.style.display = '';
          
          // Clear all selections when switching modes
          selectedImageIds.clear();
          updateBulkBar();
          
          // Show Actions dropdown, hide Restore button when leaving trash mode
          const actionsDropdown = document.getElementById('heirgapr-bulk-actions-dropdown');
          const restoreBtn = document.getElementById('heirgapr-bulk-restore-btn');
          if (actionsDropdown) actionsDropdown.style.display = 'block';
          if (restoreBtn) restoreBtn.style.display = 'none';
          
          // Refresh trash count for cross-session accuracy
          ajax('heirgapr_get_deleted_count').then(res => {
            if (res.success) {
              deletedImageCount = res.data.deleted_count || 0;
              if (deletedCountText) {
                deletedCountText.textContent = `Trash (${deletedImageCount})`;
              }
            }
          }).catch(err => {
          // Silently handle error
        });
          
          // Refresh filter counts when exiting trash mode
          refreshFilterDropdowns();
          
          load(true);
        });
      }
    }
    
    initTrashMode();
  }

  // --- Filter event listeners ---
  // Year dropdown filter - auto filter on change
  const yearDropdown = document.getElementById('heirgapr-year');
  if (yearDropdown) {
    yearDropdown.addEventListener('change', () => {
      currentFilters.year = yearDropdown.value;
      renderBreadcrumbs();
      load(true);
    });
    
    // Hide year dropdown for public shares
    if (window.HEIRLOOM_LIMITS?.isPublicAccess) {
      const wrapper = yearDropdown.closest('.heirgapr-year-filter-wrapper');
      if (wrapper) {
        wrapper.style.display = 'none';

      }
    }
  }

  // Collection dropdown filter - auto filter on change
  const collectionDropdown = document.getElementById('heirgapr-collection');
  if (collectionDropdown) {
    collectionDropdown.addEventListener('change', () => {
      console.log('[DEBUG] Collection dropdown changed, value:', collectionDropdown.value);
      currentFilters.collection = collectionDropdown.value;
      currentFilters.album = 'all'; // Reset album filter when collection changes
      
      const albumDropdown = document.getElementById('heirgapr-album');
      if (albumDropdown) {
        albumDropdown.value = 'all'; // Reset album dropdown to 'all'
      }
      
      console.log('[DEBUG] currentFilters.collection set to:', currentFilters.collection);
      
      // Refresh album dropdown to show only albums in the selected collection
      if (currentFilters.collection !== 'all') {
        ajax('heirgapr_get_albums_for_collection_picker', { collection_id: currentFilters.collection }).then(res => {
          const albums = getCollectionPickerAlbums(res);
          const albumDropdown = document.getElementById('heirgapr-album');
          if (albumDropdown) {
            albumDropdown.innerHTML = '<option value="all">All Albums</option>';
            albums.forEach(album => {
              // Only include albums that are in the collection
              if (album.in_collection) {
                const option = document.createElement('option');
                option.value = album.id;
                option.textContent = album.name;
                albumDropdown.appendChild(option);
              }
            });
          }
        }).catch(err => {
          console.error('Error loading collection albums:', err);
        });
      } else {
        // If collection is 'all', show all albums
        refreshFilterDropdowns();
      }
      
      renderBreadcrumbs();
      load(true);
    });
    
    // Hide collection dropdown for public shares
    if (window.HEIRLOOM_LIMITS?.isPublicAccess) {
      const wrapper = collectionDropdown.closest('.heirgapr-filter-collection');
      if (wrapper) {
        wrapper.style.display = 'none';

      }
    }
  }

  // Album dropdown filter - auto filter on change
  const albumDropdown = document.getElementById('heirgapr-album');
  if (albumDropdown) {
    albumDropdown.addEventListener('change', () => {
      currentFilters.album = albumDropdown.value;
      renderBreadcrumbs();
      load(true);
    });
    
    // Hide album dropdown for public album/person shares
    if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareTargetId > 0) {
      const wrapper = albumDropdown.closest('.heirgapr-album-filter-wrapper');
      if (wrapper) {
        wrapper.style.display = 'none';

      }
    }
  }

  // Person dropdown filter - auto filter on change
  const personDropdown = document.getElementById('heirgapr-person');
  if (personDropdown) {
    personDropdown.addEventListener('change', () => {
      currentFilters.person = personDropdown.value;
      renderBreadcrumbs();
      load(true);
    });
    
    // Hide person dropdown for public person shares
    if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareTargetId > 0 && window.HEIRLOOM_LIMITS?.shareType === 'person') {
      const wrapper = personDropdown.closest('.heirgapr-filter');
      if (wrapper) {
        wrapper.style.display = 'none';

      }
    }
  }

  // Reset button functionality (now Clear all)
  const clearAllBtn = document.getElementById('heirgapr-clear-all');
  if (clearAllBtn) {
    clearAllBtn.addEventListener('click', () => {
      // Reset all filters to default values
      currentFilters.year = 'all';
      currentFilters.album = 'all';
      currentFilters.person = 'all';
      currentFilters.loc = '';
      currentFilters.collection = 'all';
      currentFilters.caption = '';
      
      // Reset dropdown values
      if (yearDropdown) yearDropdown.value = 'all';
      if (albumDropdown) albumDropdown.value = 'all';
      
      // Reset person dropdown
      const personDropdown = document.getElementById('heirgapr-person');
      if (personDropdown) personDropdown.value = 'all';
      
      // Reset collection dropdown
      const collectionDropdown = document.getElementById('heirgapr-collection');
      if (collectionDropdown) collectionDropdown.value = 'all';
      
      // Reset location input
      const locInput = document.getElementById('heirgapr-loc');
      if (locInput) locInput.value = '';
      
      // Reset caption input
      const captionInput = document.getElementById('heirgapr-caption-filter');
      if (captionInput) captionInput.value = '';
      
      // Reload gallery with all results
      load(true);
    });
  }

  // Location search with debounce
  const locInput = document.getElementById('heirgapr-loc');
  let locDebounceTimer = null;

  function performLocationFilter() {
    const searchValue = locInput.value.trim();
    currentFilters.loc = searchValue;
    renderBreadcrumbs();
    load(true); // Reset and reload gallery with new filter
  }

  if (locInput) {
    locInput.addEventListener('input', () => {
      // Clear any existing timeout
      if (locDebounceTimer) {
        clearTimeout(locDebounceTimer);
      }
      
      
      // Set a new timeout for 500ms after the last keystroke
      locDebounceTimer = setTimeout(() => {
        performLocationFilter();
        locDebounceTimer = null;
      }, 500);
    });
  }

  // Caption search with debounce
  const captionInput = document.getElementById('heirgapr-caption-filter');
  let captionDebounceTimer = null;

  function performCaptionFilter() {
    const searchValue = captionInput.value.trim();
    currentFilters.caption = searchValue;
    renderBreadcrumbs();
    load(true); // Reset and reload gallery with new filter
  }

  if (captionInput) {
    captionInput.addEventListener('input', () => {
      // Clear any existing timeout
      if (captionDebounceTimer) {
        clearTimeout(captionDebounceTimer);
      }
      
      
      // Set a new timeout for 500ms after the last keystroke
      captionDebounceTimer = setTimeout(() => {
        performCaptionFilter();
        captionDebounceTimer = null;
      }, 500);
    });
  }

  // Render breadcrumbs showing active filters
  function renderBreadcrumbs() {
    const breadcrumbContainer = document.getElementById('heirgapr-filter-breadcrumbs');
    const breadcrumbPills = document.getElementById('heirgapr-breadcrumb-pills');
    if (!breadcrumbPills) return;
    
    breadcrumbPills.innerHTML = '';
    const pills = [];
    
    // Year breadcrumb
    if (currentFilters.year && currentFilters.year !== 'all') {
      const yearLabel = currentFilters.year === '-1' ? 'Unknown' : currentFilters.year;
      pills.push({
        label: `Year: ${yearLabel}`,
        filterType: 'year',
        filterValue: currentFilters.year
      });
    }
    
    // Collection breadcrumb
    if (currentFilters.collection && currentFilters.collection !== 'all') {
      const collectionOption = Array.from(collectionDropdown.options).find(opt => opt.value === currentFilters.collection);
      const collectionName = collectionOption ? collectionOption.text : currentFilters.collection;
      pills.push({
        label: `Collection: ${collectionName}`,
        filterType: 'collection',
        filterValue: currentFilters.collection
      });
    }
    
    // Album breadcrumb
    if (currentFilters.album && currentFilters.album !== 'all') {
      const albumOption = Array.from(albumDropdown.options).find(opt => opt.value === currentFilters.album);
      const albumName = albumOption ? albumOption.text : currentFilters.album;
      pills.push({
        label: `Album: ${albumName}`,
        filterType: 'album',
        filterValue: currentFilters.album
      });
    }
    
    // People breadcrumbs
    if (currentFilters.person && currentFilters.person !== 'all') {
      const termId = parseInt(currentFilters.person); // Convert string to number
      const person = allPeopleOptions.find(p => p.id === termId);
      const name = person ? person.name : 'Unknown';
      pills.push({
        label: `People: ${name}`,
        filterType: 'people',
        filterValue: termId
      });
    }
    
    // Location breadcrumb
    if (currentFilters.loc && currentFilters.loc.trim()) {
      pills.push({
        label: `Location: ${currentFilters.loc}`,
        filterType: 'location',
        filterValue: currentFilters.loc
      });
    }
    
    // Caption breadcrumb
    if (currentFilters.caption && currentFilters.caption.trim()) {
      pills.push({
        label: `Caption: ${currentFilters.caption}`,
        filterType: 'caption',
        filterValue: currentFilters.caption
      });
    }
    
    // Update hasFilterTerms class on container
    if (breadcrumbContainer) {
      if (pills.length > 0) {
        breadcrumbContainer.classList.add('hasFilterTerms');
      } else {
        breadcrumbContainer.classList.remove('hasFilterTerms');
      }
    }
    
    // Render pills
    pills.forEach(pill => {
      const pillEl = document.createElement('div');
      pillEl.className = 'heirgapr-breadcrumb-pill';
      pillEl.innerHTML = `
        ${pill.label}
        <span class="heirgapr-breadcrumb-pill-remove" data-filter-type="${pill.filterType}" data-filter-value="${pill.filterValue}">×</span>
      `;
      breadcrumbPills.appendChild(pillEl);
    });
    
    // Add click handlers to remove buttons
    document.querySelectorAll('.heirgapr-breadcrumb-pill-remove').forEach(btn => {
      btn.addEventListener('click', (e) => {
        const filterType = e.target.dataset.filterType;
        const filterValue = e.target.dataset.filterValue;
        
        if (filterType === 'year') {
          currentFilters.year = 'all';
          if (yearDropdown) yearDropdown.value = 'all';
        } else if (filterType === 'collection') {
          currentFilters.collection = 'all';
          const collectionDropdown = document.getElementById('heirgapr-collection');
          if (collectionDropdown) collectionDropdown.value = 'all';
        } else if (filterType === 'album') {
          currentFilters.album = 'all';
          if (albumDropdown) albumDropdown.value = 'all';
        } else if (filterType === 'people') {
          currentFilters.person = 'all';
          const personDropdown = document.getElementById('heirgapr-person');
          if (personDropdown) personDropdown.value = 'all';
        } else if (filterType === 'location') {
          currentFilters.loc = '';
          const locInput = document.getElementById('heirgapr-loc');
          if (locInput) locInput.value = '';
        } else if (filterType === 'caption') {
          currentFilters.caption = '';
          const captionInput = document.getElementById('heirgapr-caption-filter');
          if (captionInput) captionInput.value = '';
        }
        
        load(true);
      });
    });
  }

  // Apply button removed - filters now auto-trigger on change

  // --- Location Cloud ---
  const toggleLocationsBtn = document.getElementById('heirgapr-toggle-locations');
  const locationCloud = document.getElementById('heirgapr-location-cloud');
  let showAllLocations = false;

  function renderLocationCloud(locations) {
    if (!locationCloud) return;
    
    // Clear existing content
    locationCloud.innerHTML = '';
    
    if (!locations || locations.length === 0) {
      locationCloud.innerHTML = '<div class="heirgapr-location-cloud-empty">No locations found</div>';
      return;
    }
    
    // Create header with close button
    const header = document.createElement('div');
    header.className = 'heirgapr-location-cloud-header';
    
    const label = document.createElement('span');
    label.className = 'heirgapr-location-cloud-label';
    label.textContent = 'Popular Locations';
    header.appendChild(label);
    
    const closeBtn = document.createElement('button');
    closeBtn.className = 'heirgapr-location-cloud-close';
    closeBtn.type = 'button';
    closeBtn.textContent = '×';
    closeBtn.addEventListener('click', () => {
      locationCloud.style.display = 'none';
      if (toggleLocationsBtn) {
        toggleLocationsBtn.textContent = '📍 See common locations';
      }
    });
    header.appendChild(closeBtn);
    locationCloud.appendChild(header);
    
    // Determine which locations to show (cap at 10 unless expanded)
    const locationsToShow = showAllLocations ? locations : locations.slice(0, 10);
    
    // Find max count for sizing
    const maxCount = Math.max(...locationsToShow.map(l => parseInt(l.count) || 0));
    
    // Create location tags
    const tagsContainer = document.createElement('div');
    tagsContainer.className = 'heirgapr-location-tags';
    
    locationsToShow.forEach(loc => {
      const count = parseInt(loc.count) || 0;
      const ratio = maxCount > 0 ? count / maxCount : 0.5;
      const fontSizePercent = 80 + (ratio * 120); // Range from 80% to 200%
      
      const tag = document.createElement('div');
      tag.className = 'heirgapr-location-tag';
      tag.style.fontSize = `${fontSizePercent}%`;
      tag.style.cursor = 'pointer';
      
      const nameSpan = document.createElement('span');
      nameSpan.textContent = loc.location;
      tag.appendChild(nameSpan);
      
      const countSpan = document.createElement('small');
      countSpan.textContent = ` (${count})`;
      tag.appendChild(countSpan);
      
      // Click handler - set location filter and close cloud
      tag.addEventListener('click', () => {
        if (locInput) {
          locInput.value = loc.location;
          currentFilters.loc = loc.location;
          load(true);
        }
        // Close the cloud
        if (locationCloud) {
          locationCloud.style.display = 'none';
          if (toggleLocationsBtn) {
            toggleLocationsBtn.textContent = '📍 See common locations';
          }
        }
      });
      
      tagsContainer.appendChild(tag);
    });
    
    locationCloud.appendChild(tagsContainer);
    
    // Add "See more" button if there are more than 10 locations
    if (locations.length > 10 && !showAllLocations) {
      const seeMoreBtn = document.createElement('button');
      seeMoreBtn.type = 'button';
      seeMoreBtn.className = 'btn btn-sm btn-outline-secondary mt-2';
      seeMoreBtn.textContent = `See more locations (${locations.length - 10} more)`;
      seeMoreBtn.addEventListener('click', () => {
        showAllLocations = true;
        renderLocationCloud(locations);
      });
      locationCloud.appendChild(seeMoreBtn);
    }
    
    // Add "Show less" button if expanded
    if (showAllLocations && locations.length > 10) {
      const showLessBtn = document.createElement('button');
      showLessBtn.type = 'button';
      showLessBtn.className = 'btn btn-sm btn-outline-secondary mt-2';
      showLessBtn.textContent = 'Show less locations';
      showLessBtn.addEventListener('click', () => {
        showAllLocations = false;
        renderLocationCloud(locations);
      });
      locationCloud.appendChild(showLessBtn);
    }
  }

  // Pre-populate location cloud on first page load when locations are cached
  function initializeLocationCloud() {
    if (cachedLocations.length > 0) {
      renderLocationCloud(cachedLocations);
    }
  }

  if (toggleLocationsBtn && locationCloud) {
    toggleLocationsBtn.addEventListener('click', () => {
      
      if (locationCloud.style.display === 'none' || !locationCloud.style.display) {
        // Show cloud - locations should already be cached from page load
        locationCloud.style.display = 'block';
        toggleLocationsBtn.textContent = '📍 Hide locations';
      } else {
        // Hide cloud
        locationCloud.style.display = 'none';
        toggleLocationsBtn.textContent = '📍 See common locations';
      }
    });
  }

  // Startup diagnostics
  // Gallery initialized
  // 
  // 
  // 

  // ========================================
  // ADMIN DASHBOARD: UNIFIED UPLOAD & IMPORT
  // ========================================
  // Only run this if we're on the dashboard (check for upload elements)
  const intakeSection = document.getElementById('heirgapr-intake-section');
  if (intakeSection) {
  if (typeof ajaxurl === 'undefined') {
    if (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.ajax) {
      window.ajaxurl = heirgaprDashboard.ajax;
    }
    // SECURITY: AJAX URL must be localized via wp_localize_script() in PHP
    // Never use hardcoded paths - rely on heirgaprDashboard.ajax set by WordPress
  }
  
  if (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.nonce) {
    window.heirgapr_admin_nonce = heirgaprDashboard.nonce;
  } else {
    const nonceInput = document.getElementById('heirgapr-admin-nonce');
    if (nonceInput) {
      window.heirgapr_admin_nonce = nonceInput.value;
    }
  }
  
  // Upload queue management
  let uploadQueue = [];
  
  // Expose uploadQueue to global scope
  window.uploadQueue = uploadQueue;
  
  // DOM elements
  const dropzone = document.getElementById('heirgapr-dropzone');
  const fileInput = document.getElementById('heirgapr-file-input');
  const uploadQueueDiv = document.getElementById('heirgapr-upload-queue');
  const uploadListDiv = document.getElementById('heirgapr-upload-list');
  const processingProgressDiv = document.getElementById('heirgapr-processing-progress');

  // Dropzone handlers - handled by initializeUploadHandlers() and initializeUploadDestination()
  // functions defined outside DOMContentLoaded to ensure they attach even though gallery.js
  // loads in the footer after DOMContentLoaded fires

  function handleFileSelection(files) {
    for (let file of files) {
      window.uploadQueue.push({
        file: file,
        name: file.name,
        size: file.size,
        progress: 0,
        status: 'pending'
      });
    }
    renderUploadQueue();
  }

  // Expose to global scope so external handlers can call it
  window.handleFileSelection = handleFileSelection;

  function renderUploadQueue() {
    if (window.uploadQueue.length === 0) {
      uploadQueueDiv.classList.remove('heirgapr-is-visible');
      uploadQueueDiv.classList.add('heirgapr-hidden');
      return;
    }
    
    uploadQueueDiv.classList.add('heirgapr-is-visible');
    uploadQueueDiv.classList.remove('heirgapr-hidden');
    document.getElementById('heirgapr-queue-count').textContent = window.uploadQueue.length;
    document.getElementById('heirgapr-queue-plural').textContent = window.uploadQueue.length !== 1 ? 's' : '';
    
    uploadListDiv.innerHTML = window.uploadQueue.map((item, idx) => {
      let statusHtml = '';
      if (item.status !== 'pending') {
        let color = item.status === 'success' ? '#059669' : '#dc2626';
        let text = item.status === 'success' ? '✓ Complete' : '✗ ' + (item.error || 'Failed');
        statusHtml = '<p style="margin:0;font-size:11px;color:' + color + ';">' + text + '</p>';
      }
      return '<div class="heirgapr-queue-item" style="display:flex;justify-content:space-between;padding:10px;background:#f9f9f9;border-radius:6px;margin-bottom:8px;align-items:center;">' +
        '<div style="flex:1;">' +
        '<p style="margin:0;font-weight:600;font-size:14px;">' + escapeHtml(item.name) + '</p>' +
        '<p style="margin:0;font-size:12px;color:#666;">' + formatFileSize(item.size) + '</p>' +
        statusHtml +
        '</div>' +
        '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="removeFromQueue(' + idx + ')">Remove</button>' +
        '</div>';
    }).join('');
  }

  // Expose to global scope
  window.renderUploadQueue = renderUploadQueue;
  window.renderUploadQueueGlobal = renderUploadQueue;

  window.removeFromQueue = function(idx) {
    window.uploadQueue.splice(idx, 1);
    renderUploadQueue();
  };

  function formatFileSize(bytes) {
    if (bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return Math.round(bytes / Math.pow(k, i) * 100) / 100 + ' ' + sizes[i];
  }

  function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
  }

  // Clear queue button
  if (uploadClearBtn) {
    uploadClearBtn.addEventListener('click', () => {

      window.uploadQueue = [];
      renderUploadQueueGlobal();
    });
  }

  // Assign the real function to the global handler
  // (This is now defined globally before DOMContentLoaded, so this line is not needed)

// Toggle details button (outside DOMContentLoaded so always active)
document.addEventListener('click', (e) => {
  const btn = e.target.closest('#heirgapr-toggle-details');
  if (!btn) return;
  
  const importLog = document.getElementById('heirgapr-import-log');
  if (!importLog) return;
  
  if (importLog.style.display === 'none' || !importLog.style.display) {
    importLog.style.display = 'block';
    btn.textContent = 'Hide Details';
  } else {
    importLog.style.display = 'none';
    btn.textContent = 'Show Details';
  }
});
  } // End intake section check

  // --- Sort Dropdown Handler ---
  const sortDropdown = document.getElementById('heirgapr-sort-by');
  if (sortDropdown) {
    sortDropdown.addEventListener('change', (e) => {

      currentSort = e.target.value;

      saveGallerySortOrder(currentSort);  // Save preference
      load(true);  // Reload gallery with new sort
    });
  }

  // ============================================
  // PRO: USER CAPABILITIES MANAGEMENT
  // ============================================
  
  // Initialize user capabilities modal and gear icons
  function initUserCapabilitiesUI() {

    
    // Universal click logger - test if ANY clicks are captured
    document.addEventListener('click', (e) => {

    }, true); // Use capture phase
    
    // Only show for Pro users (check if heirgaprDashboard.isPro is set)
    if (typeof heirgaprDashboard === 'undefined' || !heirgaprDashboard || !heirgaprDashboard.isPro) {

      return;
    }



    // Listen for clicks on capability gear icons (added dynamically to user table)
    document.addEventListener('click', (e) => {

      if (e.target.classList.contains('heirgapr-user-capabilities-btn')) {

        const userId = e.target.dataset.userId;
        openUserCapabilitiesModal(userId);
      } else if (e.target.closest('.heirgapr-user-capabilities-btn')) {

        // Fallback in case click is on child element
        const btn = e.target.closest('.heirgapr-user-capabilities-btn');
        const userId = btn.dataset.userId;
        openUserCapabilitiesModal(userId);
      }
    });
  }

  /**
   * Open modal to edit user capabilities
   */
  function openUserCapabilitiesModal(userId) {
    // Fetch current capabilities
    ajax('heirgapr_get_user_capabilities', { user_id: userId }).then(res => {
      // Check for auth/permission errors first
      if (handleAjaxError(res)) {
        return;
      }
      
      if (!res.success) {
        showToast('Failed to load capabilities: ' + (res.data?.message || 'Unknown error'), 'error');
        return;
      }

      const user = res.data.user;
      const capabilities = res.data.capabilities;
      const customizableCapabilities = res.data.customizable_capabilities || [];
      const capabilityLabels = res.data.capability_display_names || {};

      // Debug: log the user object


      // Build form checkboxes dynamically from customizableCapabilities (excludes non-customizable like can_view_gallery)
      let formHTML = '<div style="margin-bottom: 8px; font-size: 0.9em; color: #374151;"><strong>User can:</strong></div><form id="heirgapr-capabilities-form">';
      customizableCapabilities.forEach(cap => {
        let label = capabilityLabels[cap] || cap.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
        // Remove "Can " prefix if present
        if (label.startsWith('Can ')) {
          label = label.substring(4);
        }
        
        // Add asterisk for engagement add-on capabilities
        const isAddonCapability = cap === 'can_like' || cap === 'can_comment';
        if (isAddonCapability) {
          label += ' *';
        }
        
        const checked = capabilities[cap] === '1' ? 'checked' : '';
        formHTML += `
          <div class="heirgapr-capability-checkbox">
            <label>
              <input type="checkbox" name="${cap}" ${checked}>
              <span>${label}</span>
            </label>
          </div>
        `;
      });

      // Add view-only checkbox
      formHTML += `
        <div class="heirgapr-capability-checkbox heirgapr-capability-checkbox-full-width">
          <label>
            <input type="checkbox" name="view_only" id="heirgapr-view-only-checkbox" ${capabilities.view_only ? 'checked' : ''}>
            <span style="font-weight: bold; color: #e74c3c;">View-only mode (disables all edits)</span>
          </label>
        </div>
      </form>
      
      <!-- Footnote for add-on capabilities -->
      <div style="margin-top: 16px; padding-top: 16px; border-top: 1px solid #e5e7eb; font-size: 0.85em; color: #6b7280;">
        <p style="margin: 0;"><span style="font-weight: 500;">*</span> requires Engagement Add-on</p>
      </div>`;

      // Build modal HTML
      const modalHTML = `
        <div class="heirloom-ui modal-wrapper" id="heirgapr-capabilities-modal" data-role-defaults='${JSON.stringify(res.data.roleDefaults)}' data-current-capabilities='${JSON.stringify(capabilities)}'>
          <div class="modal-dialog">
            <div class="modal-content">
              <div class="modal-header">
                <span>Custom Capabilities</span>
                <button type="button" class="btn-close" data-heirloom-dismiss="modal" aria-label="Close">&times;</button>
              </div>
              <div class="modal-body">
                <div class="heirgapr-capabilities-user-info">
                  <div class="heirgapr-capabilities-info-item">
                    User: <span class="heirgapr-capabilities-info-value">${(() => {
                      if (user.first_name && user.last_name) return `${user.first_name} ${user.last_name}`;
                      if (user.first_name) return user.first_name;
                      if (user.last_name) return user.last_name;
                      return user.email;
                    })()}</span>
                  </div>
                  <div class="heirgapr-capabilities-info-item">Current Role: <span class="heirgapr-capabilities-info-value role">${heirgaprDashboard.roleDisplayNames[user.role] || user.role}</span></div>
                </div>
                ${formHTML}
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="heirgapr-capabilities-reset" data-user-id="${user.id}">Reset to Role Defaults</button>
                <button type="button" class="btn btn-secondary" data-heirloom-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="heirgapr-capabilities-save" data-user-id="${user.id}">Save Changes</button>
              </div>
            </div>
          </div>
        </div>
      `;

      // Remove existing modal if any
      const existingModal = document.getElementById('heirgapr-capabilities-modal');
      if (existingModal) {
        existingModal.closest('.heirloom-ui')?.remove();
      }

      // Insert new modal
      document.body.insertAdjacentHTML('beforeend', modalHTML);

      // Open modal using HeirloomUI
      const modal = document.getElementById('heirgapr-capabilities-modal');
      if (window.HeirloomUI && window.HeirloomUI.openModal) {
        window.HeirloomUI.openModal(modal);
      }

      // Manual close handlers for dynamically created modal
      const closeBtn = modal.querySelector('.btn-close');
      const cancelBtn = modal.querySelector('.modal-footer [data-heirloom-dismiss="modal"]');
      
      const closeModal = () => {
        modal.remove();
        document.body.style.overflow = '';
      };
      
      if (closeBtn) {
        closeBtn.addEventListener('click', closeModal);
      }
      if (cancelBtn) {
        cancelBtn.addEventListener('click', closeModal);
      }
      
      // Close on backdrop click
      modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
      });

      // Attach save handler
      const saveBtn = document.getElementById('heirgapr-capabilities-save');
      if (saveBtn) {
        saveBtn.addEventListener('click', () => {
          saveUserCapabilities(user.id, modal);
        });
      }

      // Attach reset handler
      const resetBtn = document.getElementById('heirgapr-capabilities-reset');
      if (resetBtn) {
        resetBtn.addEventListener('click', () => {
          resetUserCapabilities(user.id, modal);
        });
      }

      // View-only checkbox handler: mutually exclusive with other customizable capabilities
      // Note: can_view_gallery is always enabled (non-customizable), so view-only mode just disables editing capabilities
      const form = modal.querySelector('form#heirgapr-capabilities-form');
      const viewOnlyCheckbox = form ? form.querySelector('#heirgapr-view-only-checkbox') : null;
      
      if (form) {
        // Get all capability checkboxes (both view-only and regular)
        const allCheckboxes = form.querySelectorAll('input[type="checkbox"]');
        
        // When view-only is toggled
        if (viewOnlyCheckbox) {
          viewOnlyCheckbox.addEventListener('change', (e) => {
            if (e.target.checked) {
              // View-only is now checked: uncheck all others
              allCheckboxes.forEach(cb => {
                if (cb.id !== 'heirgapr-view-only-checkbox') {
                  cb.checked = false;
                }
              });
            }
          });
        }
        
        // When any other checkbox is toggled
        allCheckboxes.forEach(checkbox => {
          if (checkbox.id !== 'heirgapr-view-only-checkbox') {
            checkbox.addEventListener('change', (e) => {
              if (e.target.checked && viewOnlyCheckbox.checked) {
                // Another checkbox is now checked and view-only is checked: uncheck view-only
                viewOnlyCheckbox.checked = false;
              }
            });
          }
        });
      }
    });
  }

  /**
   * Save user capabilities
   */
  function saveUserCapabilities(userId, modal) {
    const form = document.getElementById('heirgapr-capabilities-form');
    if (!form) return;

    const formData = {
      user_id: userId,
    };

    // Collect checked capabilities (exclude view_only - it's UI-only)
    form.querySelectorAll('input[type="checkbox"]').forEach(checkbox => {
      if (checkbox.name !== 'view_only' && checkbox.checked) {
        formData[checkbox.name] = '1';
      }
    });

    ajax('heirgapr_set_user_capabilities', formData).then(res => {
      if (res.success) {
        showToast(res.data.message, 'success');
        
        // Call the AJAX handler to get the source-of-truth on custom capabilities
        ajax('heirgapr_check_user_custom_capabilities', { user_id: userId }).then(checkRes => {
          if (checkRes.success) {
            const customIndicator = document.querySelector(`.user-role-custom-indicator[data-user-id="${userId}"]`);
            if (customIndicator) {
              if (checkRes.data.has_custom) {
                customIndicator.classList.remove('heirgapr-invisible');
              } else {
                customIndicator.classList.add('heirgapr-invisible');
              }
            }
          }
          
          // Remove modal and restore scroll
          modal.remove();
          document.body.style.overflow = '';
        });
      } else {
        showToast('Error: ' + (res.data?.message || 'Failed to save'), 'error');
      }
    });
  }

  /**
   * Show a confirmation dialog
   */
  function showConfirmDialog(title, message, onConfirm, confirmButtonText = 'Confirm', cancelButtonText = 'Cancel', isDanger = false) {
    const existingModal = document.getElementById('heirgapr-confirm-modal-wrapper');
    if (existingModal) {
      existingModal.remove();
    }

    const buttonClass = isDanger ? 'btn btn-danger' : 'btn btn-primary';
    const modalHtml = `
      <div id="heirgapr-confirm-modal-wrapper" class="heirloom-ui modal-wrapper">
        <div class="modal-dialog">
          <div class="modal-content">
            <div class="modal-header">
              <h5 class="modal-title">${title}</h5>
              <button type="button" class="modal-close" aria-label="Close">&times;</button>
            </div>
            <div class="modal-body">
              ${message}
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-outline-secondary" id="heirgapr-confirm-cancel">${cancelButtonText}</button>
              <button type="button" class="${buttonClass}" id="heirgapr-confirm-ok">${confirmButtonText}</button>
            </div>
          </div>
        </div>
      </div>
    `;

    document.body.insertAdjacentHTML('beforeend', modalHtml);
    const wrapper = document.getElementById('heirgapr-confirm-modal-wrapper');

    const closeModal = () => {
      wrapper.remove();
    };

    // Close button
    wrapper.querySelector('.modal-close').addEventListener('click', closeModal);

    // Cancel button
    document.getElementById('heirgapr-confirm-cancel').addEventListener('click', closeModal);

    // Confirm button
    document.getElementById('heirgapr-confirm-ok').addEventListener('click', () => {
      closeModal();
      if (onConfirm) onConfirm();
    });

    // Backdrop click
    wrapper.addEventListener('click', (e) => {
      if (e.target === wrapper) closeModal();
    });
  }

  /**
   * Show role change confirmation with capability comparison
   */
  function showRoleChangeConfirmation(userId, oldRole, newRole, selectElement) {
    // Use server-provided capability defaults (single source of truth from PHP)
    const roleCapabilityDefaults = heirgaprDashboard.roleCapabilityDefaults;
    const capabilityDisplayNames = heirgaprDashboard.capabilityDisplayNames;

    const oldCaps = roleCapabilityDefaults[oldRole];
    const newCaps = roleCapabilityDefaults[newRole];
    
    // Build comparison table
    let message = `<div class="heirgapr-role-comparison-wrapper">`;
    
    // Add critical warning for admin-related changes
    if (oldRole === 'admin' || newRole === 'admin') {
      message += `<div style="background:#fef3cd;border:1px solid #ffc107;border-radius:4px;padding:12px;margin-bottom:15px;">`;
      if (oldRole === 'admin') {
        message += `<strong style="color:#856404;">⚠️ Warning: Removing Admin Access</strong><br>`;
        message += `<span style="color:#856404;font-size:0.9em;">This user will lose full control of the photo library and system settings. They will no longer be able to manage users, albums, or system configurations.</span>`;
      } else {
        message += `<strong style="color:#856404;">⚠️ Warning: Granting Admin Access</strong><br>`;
        message += `<span style="color:#856404;font-size:0.9em;">This user will have full control of the photo library, user management, and all system settings. Only grant admin access to trusted users.</span>`;
      }
      message += `</div>`;
    }
    
    message += `<p class="heirgapr-role-comparison-title">Change role from <strong>${heirgaprDashboard.roleDisplayNames[oldRole] || oldRole}</strong> to <strong>${heirgaprDashboard.roleDisplayNames[newRole] || newRole}</strong>?</p>`;
    
    message += `<table class="heirgapr-role-comparison-table">`;
    message += `<thead><tr><th>Capability</th><th>${oldRole}</th><th>${newRole}</th></tr></thead>`;
    message += `<tbody>`;
    
    // Iterate through capabilities in definition order (not alphabetical)
    // Pro-only capabilities are defined in CAPABILITY_DEFINITIONS and passed via heirgaprDashboard
    const proOnlyCapabilities = heirgaprDashboard.proOnlyCapabilities || [];
    const capKeys = Object.keys(oldCaps);
    
    for (const cap of capKeys) {
      const isProOnly = proOnlyCapabilities.includes(cap);
      const capName = capabilityDisplayNames[cap] || cap.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
      const displayName = isProOnly ? `${capName} <span style="color:#999;font-size:0.85em;">(Pro only)</span>` : capName;
      
      // Convert PHP string values ('1'/'0') to boolean
      const oldVal = oldCaps[cap] === '1' || oldCaps[cap] === true;
      const newVal = newCaps[cap] === '1' || newCaps[cap] === true;
      
      const oldIcon = oldVal ? '✓' : '✗';
      const newIcon = newVal ? '✓' : '✗';
      
      // Determine highlight class for new role cell
      let newCellClass = '';
      if (oldVal && !newVal) {
        newCellClass = ' heirgapr-capability-lost';
      } else if (!oldVal && newVal) {
        newCellClass = ' heirgapr-capability-gained';
      }
      
      message += `<tr><td>${displayName}</td><td>${oldIcon}</td><td class="${newCellClass}">${newIcon}</td></tr>`;
    }
    
    message += `</tbody></table>`;
    
    // Add legend
    message += `<div class="heirgapr-role-comparison-legend"><p><span class="heirgapr-capability-badge gained">Gained</span><span class="heirgapr-capability-badge lost">Lost</span></p></div>`;
    message += `</div>`;
    
    showConfirmDialog('Change User Role', message, () => {
      updateUserRole(userId, newRole, selectElement);
    }, 'Change Role', 'Cancel', () => {
      // Cancel callback: hide dropdown, show label
      selectElement.style.display = 'none';
      const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
      if (label) label.style.display = 'inline-block';
      selectElement.value = oldRole;
    });
  }

  /**
   * Update user role via AJAX
   */
  function updateUserRole(userId, newRole, selectElement) {
    ajax('heirgapr_update_user_role', { user_id: userId, role: newRole })
    .then(data => {
      if (handleAjaxError(data)) {
        selectElement.classList.add('heirgapr-hidden');
        const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
        if (label) label.classList.remove('heirgapr-hidden');
        selectElement.value = selectElement.dataset.currentRole;
        return;
      }

      if (data.success) {
        const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
        if (label) {
          label.textContent = heirgaprDashboard.roleDisplayNames[newRole] || newRole;
          label.dataset.currentRole = newRole;
          label.classList.remove('heirgapr-hidden');
        }
        const oldRole = selectElement.dataset.currentRole;
        
        selectElement.value = newRole;
        selectElement.dataset.currentRole = newRole;
        selectElement.classList.add('heirgapr-hidden');
        
        if (oldRole && oldRole !== newRole) {
          const oldCard = document.querySelector(`.heirgapr-user-card[data-role-count="${oldRole}"]`);
          const newCard = document.querySelector(`.heirgapr-user-card[data-role-count="${newRole}"]`);
          
          if (oldCard) {
            const oldCountEl = oldCard.querySelector('.heirgapr-user-card-count');
            if (oldCountEl) {
              const oldCount = parseInt(oldCountEl.textContent) || 0;
              oldCountEl.textContent = Math.max(0, oldCount - 1);
            }
          }
          
          if (newCard) {
            const newCountEl = newCard.querySelector('.heirgapr-user-card-count');
            if (newCountEl) {
              const newCount = parseInt(newCountEl.textContent) || 0;
              newCountEl.textContent = newCount + 1;
            }
          }
        }
        
        // Call the AJAX handler to get the source-of-truth on custom capabilities
        // (when role changes, custom capabilities are typically cleared)
        ajax('heirgapr_check_user_custom_capabilities', { user_id: userId }).then(checkRes => {
          if (checkRes.success) {
            const customIndicator = document.querySelector(`.user-role-custom-indicator[data-user-id="${userId}"]`);
            if (customIndicator) {
              if (checkRes.data.has_custom) {
                customIndicator.classList.remove('heirgapr-invisible');
              } else {
                customIndicator.classList.add('heirgapr-invisible');
              }
            }
          }
        });
        
        showToast(heirgaprDashboard.i18n.roleUpdated, 'success');
      }
    })
    .catch(err => {

      showToast(heirgaprDashboard.i18n.networkError, 'error');
      selectElement.classList.add('heirgapr-hidden');
      const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
      if (label) label.classList.remove('heirgapr-hidden');
      selectElement.value = selectElement.dataset.currentRole;
    });
  }

  /**
   * Reset user capabilities to role defaults
   */
  function resetUserCapabilities(userId, modal) {
    try {
      // Get role defaults and current capabilities from modal data attributes
      const roleDefaults = JSON.parse(modal.getAttribute('data-role-defaults') || '{}');
      const currentCapabilities = JSON.parse(modal.getAttribute('data-current-capabilities') || '{}');
      
      // Separate adding and removing capabilities
      let addingCaps = [];
      let removingCaps = [];
      let changesCount = 0;
      
      // Show all customizable capabilities
      const customizableCaps = heirgaprDashboard.customizableCapabilities || [];
      customizableCaps.forEach(cap => {
        const current = currentCapabilities[cap];
        const willBe = roleDefaults[cap];
        
        if (current !== willBe) {
          changesCount++;
          const capLabel = heirgaprDashboard.capabilityDisplayNames[cap] || cap;
          // Remove "Can " prefix from label for cleaner output
          let cleanLabel = capLabel;
          if (cleanLabel.startsWith('Can ')) {
            cleanLabel = cleanLabel.substring(4);
          }
          
          const isAdding = current === '0' && willBe === '1';
          if (isAdding) {
            addingCaps.push(cleanLabel);
          } else {
            removingCaps.push(cleanLabel);
          }
        }
      });
      
      // Build two-column layout
      let changesHTML = '<div class="heirgapr-capability-changes-list">';
      
      // Left column: adding capabilities
      changesHTML += '<div class="heirgapr-capability-changes-column">';
      if (addingCaps.length > 0) {
        changesHTML += '<div class="heirgapr-capability-changes-column-label adding">✓ Adding</div>';
        addingCaps.forEach(cap => {
          changesHTML += `
            <div class="heirgapr-capability-change-item">
              <span class="heirgapr-capability-change-icon adding">✓</span>
              <span>${cap}</span>
            </div>
          `;
        });
      }
      changesHTML += '</div>';
      
      // Right column: removing capabilities
      changesHTML += '<div class="heirgapr-capability-changes-column">';
      if (removingCaps.length > 0) {
        changesHTML += '<div class="heirgapr-capability-changes-column-label removing">✕ Removing</div>';
        removingCaps.forEach(cap => {
          changesHTML += `
            <div class="heirgapr-capability-change-item">
              <span class="heirgapr-capability-change-icon removing">✕</span>
              <span>${cap}</span>
            </div>
          `;
        });
      }
      changesHTML += '</div>';
      changesHTML += '</div>';
      
      let fullMessage = `Reset this user to ${modal.querySelector('.heirgapr-capabilities-info-value.role')?.textContent || 'role'} defaults?`;
      if (changesCount > 0) {
        fullMessage += `<span class="heirgapr-capability-changes-header">${changesCount} change(s):</span>${changesHTML}`;
      } else {
        fullMessage += `<div style="margin-top: 12px;"><em style="font-size: 0.85em; color: #666;">User already at role defaults.</em></div>`;
      }
      
      showConfirmDialog(
        'Reset Capabilities',
        fullMessage,
        () => {
          // Proceed with reset API call
          ajax('heirgapr_reset_user_capabilities', { user_id: userId }).then(res => {
            if (res.success) {
              showToast(res.data.message, 'success');
              
              // Call the AJAX handler to get the source-of-truth on custom capabilities
              ajax('heirgapr_check_user_custom_capabilities', { user_id: userId }).then(checkRes => {
                if (checkRes.success) {
                  const customIndicator = document.querySelector(`.user-role-custom-indicator[data-user-id="${userId}"]`);
                  if (customIndicator) {
                    if (checkRes.data.has_custom) {
                      customIndicator.classList.remove('heirgapr-invisible');
                    } else {
                      customIndicator.classList.add('heirgapr-invisible');
                    }
                  }
                }
                
                // Remove modal and restore scroll
                modal.remove();
                document.body.style.overflow = '';
              });
            } else {
              showToast('Error: ' + (res.data?.message || 'Failed to reset'), 'error');
            }
          });
        },
        'Reset',
        'Cancel',
        true  // isDanger = true for red button
      );
    } catch (e) {
      showToast('Error: ' + e.message, 'error');
    }
  }

  // Initialize Pro features

  initUserCapabilitiesUI();



  // --- SHARING TAB INITIALIZATION (INDEPENDENT & SAFE) ---
  try {
    const sharingTab = document.getElementById('sharing-tab');
    if (sharingTab) {
      sharingTab.addEventListener('click', loadSharesForDashboard);
    } else {
      
    }
    
    // Check pause status on initial page load (before sharing tab is clicked)
    // Only check if we're on the dashboard (authenticated users only)
    const sharesContainer = document.getElementById('heirgapr-shares-container');
    if (sharesContainer) {
      checkSharesPausedStatus();
      loadSharesForDashboard();
    }
  } catch (err) {
    console.error('[Shares] ERROR during initialization:', err);
  }
// Expose functions to global scope for inline scripts in heirloom.php
window.showRoleChangeConfirmation = showRoleChangeConfirmation;
window.updateUserRole = updateUserRole;
window.copyShareLink = function(url) {
    const temp = document.createElement('textarea');
    temp.value = url;
    temp.style.position = 'fixed';
    temp.style.opacity = '0';
    document.body.appendChild(temp);
    temp.select();
    document.execCommand('copy');
    document.body.removeChild(temp);
          showToast(heirgaprDashboard.i18n.shareLinkCopied, 'success');
  };

  /**
   * Generate consistent avatar color class index based on ID
   */
  window.getConsistentAvatarColorIndex = function(termId) {
    const hash = (termId * 73856093) ^ 19349663;
    return (Math.abs(hash) % 32) + 1;
  };

  window.viewEnlargedThumbnail = function(imageSrc) {
    // Create modal
    const modal = document.createElement('div');
    modal.className = 'heirgapr-thumbnail-modal show';
    modal.innerHTML = `
      <div class="heirgapr-thumbnail-modal-content">
        <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
        <img src="${imageSrc}" alt="Enlarged thumbnail" class="heirgapr-thumbnail-modal-image" />
      </div>
    `;
    
    // Close modal on background click
    modal.addEventListener('click', function(e) {
      if (e.target === modal) {
        modal.remove();
      }
    });
    
    // Close on escape key
    const closeOnEscape = function(e) {
      if (e.key === 'Escape') {
        modal.remove();
        document.removeEventListener('keydown', closeOnEscape);
      }
    };
    document.addEventListener('keydown', closeOnEscape);
    
    document.body.appendChild(modal);
  };

  /**
   * Show enlarged avatar modal for person shares (image or initials)
   */
  window.viewEnlargedAvatar = function(avatarSrc, personName, isImage) {
    // Create modal
    const modal = document.createElement('div');
    modal.className = 'heirgapr-thumbnail-modal show';
    
    if (isImage) {
      // Image avatar
      modal.innerHTML = `
        <div class="heirgapr-thumbnail-modal-content">
          <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
          <div style="display: flex; flex-direction: column; align-items: center; gap: 15px;">
            <img src="${avatarSrc}" alt="Avatar for ${personName}" style="width: 200px; height: 200px; border-radius: 50%; object-fit: cover; border: 3px solid #e5e7eb; box-shadow: 0 4px 12px rgba(0,0,0,0.15);" />
            <p style="margin: 0; font-size: 16px; font-weight: 600; color: #333;">${personName}</p>
          </div>
        </div>
      `;
    } else {
      // Initials badge - extract color class from avatarSrc (which is the full HTML div)
      const tempDiv = document.createElement('div');
      tempDiv.innerHTML = avatarSrc;
      const badgeDiv = tempDiv.firstChild;
      
      modal.innerHTML = `
        <div class="heirgapr-thumbnail-modal-content">
          <button class="heirgapr-thumbnail-modal-close" onclick="this.closest('.heirgapr-thumbnail-modal').remove();">&times;</button>
          <div style="display: flex; flex-direction: column; align-items: center; gap: 15px;">
            <div style="width: 200px; height: 200px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 80px; font-weight: 700; color: white; ${badgeDiv.className.includes('heirgapr-avatar-color-') ? 'background: ' + getColorForAvatarClass(badgeDiv.className) : 'background: #ccc;'} box-shadow: 0 4px 12px rgba(0,0,0,0.15);">
              ${badgeDiv.innerText}
            </div>
            <p style="margin: 0; font-size: 16px; font-weight: 600; color: #333;">${personName}</p>
          </div>
        </div>
      `;
    }
    
    // Close modal on background click
    modal.addEventListener('click', function(e) {
      if (e.target === modal) {
        modal.remove();
      }
    });
    
    // Close on escape key
    const closeOnEscape = function(e) {
      if (e.key === 'Escape') {
        modal.remove();
        document.removeEventListener('keydown', closeOnEscape);
      }
    };
    document.addEventListener('keydown', closeOnEscape);
    
    document.body.appendChild(modal);
  };

  /**
   * Get background color for avatar color class
   */
  window.getColorForAvatarClass = function(className) {
    // Avatar color palette (must match CSS)
    const colors = [
      '#ec4899', '#f43f5e', '#f97316', '#eab308', '#84cc16', '#22c55e', '#10b981', '#14b8a6',
      '#06b6d4', '#0ea5e9', '#3b82f6', '#6366f1', '#8b5cf6', '#a855f7', '#d946ef', '#ec4899',
      '#ef4444', '#f97316', '#eab308', '#84cc16', '#22c55e', '#10b981', '#14b8a6', '#06b6d4',
      '#0ea5e9', '#3b82f6', '#6366f1', '#8b5cf6', '#a855f7', '#d946ef', '#ec4899', '#f43f5e'
    ];
    
    const match = className.match(/heirgapr-avatar-color-(\d+)/);
    if (match) {
      const colorIndex = parseInt(match[1]) - 1;
      return colors[colorIndex] || '#ccc';
    }
    return '#ccc';
  };

  // Check if sharing is paused and show/hide banner
  // (pauseAllShares, unpauseAllShares, and removeAllShares now defined in global scope)

/**
 * === UNIFIED MODAL RENDERER (Phase 2, April 2026) ===
 * 
 * Renders complete modal from heirgapr_get_modal_data endpoint
 * Handles both edit and read-only modes, all three field sections
 * Called on:
 * - Modal open (when user clicks an image)
 * - Arrow navigation (when user navigates between images)
 * 
 * @param {number} postId - The post ID of the heirloom_image
 * @param {boolean} isTrash - Whether viewing in trash mode (optional)
 * @returns {Promise<void>}
 */
async function renderModalFromEndpoint(postId, isTrash = false) {
  try {
    
    // SET ACTIVE ID FOR DELETE/EDIT HANDLERS
    activeId = String(postId);
    window.activeId = activeId;

    // Show metadata loader
    const metaLoader = document.getElementById('heirgapr-modal-meta-loader');
    const metaForm = document.getElementById('heirgapr-modal-meta');
    if (metaLoader) {
      metaLoader.classList.add('heirgapr-loading');
      
      // Keep loader centered in viewport of meta form
      if (metaForm) {
        const handleScroll = () => {
          const formRect = metaForm.getBoundingClientRect();
          const centerX = formRect.left + (formRect.width / 2);
          const centerY = formRect.top + (formRect.height / 2);
          metaLoader.style.left = centerX + 'px';
          metaLoader.style.top = centerY + 'px';
        };
        
        // Initial position
        handleScroll();
        
        metaForm.addEventListener('scroll', handleScroll);
        // Store listener for cleanup later
        metaLoader._scrollListener = handleScroll;
        metaLoader._metaForm = metaForm;
      }
    }

    
    // Fetch complete modal data from unified endpoint
    const response = await ajax('heirgapr_get_modal_data', {
      post_id: postId,
      is_trash: isTrash ? 1 : 0
    });

    if (!response.success) {
      // Hide loader before showing error and clean up listener
      if (metaLoader) {
        metaLoader.classList.remove('heirgapr-loading');
        
        // Clean up scroll listener
        if (metaLoader._scrollListener && metaLoader._metaForm) {
          metaLoader._metaForm.removeEventListener('scroll', metaLoader._scrollListener);
          delete metaLoader._scrollListener;
          delete metaLoader._metaForm;
        }
      }
      // Prevent cascading error modals - only show if one isn't already open
      if (!errorModalOpen) {
        errorModalOpen = true;
        showErrorModal('Failed to load image metadata');
      }
      return;
    }

    const modalData = response.data;
    const { fields, context, values } = modalData;
    

    
    // Remove any broken/unformatted custom fields from core's response
    // (These have field_id and come from core's inject_custom_fields_into_image)
    Object.keys(fields).forEach(section => {
      if (Array.isArray(fields[section])) {
        fields[section] = fields[section].filter(f => !f.field_id);
      }
    });
    
    // Custom fields are handled by their own add-on if active
    // Core gallery.js only handles core field types
    
    // FOR PUBLIC SHARES: Fetch image data separately to get URLs
    let imageUrls = null;
    if (window.HEIRLOOM_LIMITS?.isPublicAccess && window.HEIRLOOM_LIMITS?.shareType === 'image') {
      try {
        const imageResponse = await ajax('heirgapr_get_image_for_share', {
          image_id: postId,
          hash: window.HEIRLOOM_LIMITS?.shareHashFull
        });
        if (imageResponse.success && imageResponse.data) {
          imageUrls = imageResponse.data;
        }
      } catch (err) {
        console.error('[renderModalFromEndpoint] Error fetching image URLs:', err);
      }
    }
    
    // Set the modal image src if we have URLs
    if (imageUrls) {
      const modalImg = document.getElementById('heirgapr-modal-img');
      if (modalImg) {
        const fullUrl = imageUrls.full || imageUrls.thumb;
        modalImg.src = fullUrl;
      }
    }
    





    
    // Log specific dropdown field values
    fields.above?.forEach(f => {
      if (f.type === 'dropdown') {

      }
    });
    fields.standard?.forEach(f => {
      if (f.type === 'dropdown') {

      }
    });
    fields.below?.forEach(f => {
      if (f.type === 'dropdown') {

      }
    });

    // Render info section (upload and last updated info)

    const modalMeta = document.getElementById('heirgapr-modal-meta');
    const engagementExpanded = document.getElementById('heirgapr-engagement-expanded');
    
    if (modalMeta && context.upload_date && context.upload_author) {
      // Remove any existing info section first (idempotent)
      const existingInfo = modalMeta.querySelector('.heirgapr-section-info');
      if (existingInfo) {
        existingInfo.remove();

      }
      
      // Create info section div
      const infoSection = document.createElement('div');
      infoSection.className = 'heirgapr-metadata-section heirgapr-section-info';
      infoSection.id = 'heirgapr-section-info';
      
      let infoHTML = `
        <div class="heirgapr-info-line" id="heirgapr-info-upload-line">Uploaded ${context.upload_date} by ${context.upload_author}</div>
        <div class="heirgapr-info-line" id="heirgapr-info-modified-line">Last Updated ${context.modified_date} by ${context.modified_author}</div>
      `;
      
      // Add camera info section if available
      if (context.camera && typeof context.camera === 'object' && Object.keys(context.camera).length > 0) {
        infoHTML += `
        <div id="heirgapr-info-camera" class="heirgapr-camera-info-section">
          <a href="#" class="heirgapr-camera-info-toggle">Show Camera Info</a>
          <div class="heirgapr-camera-details" style="display: none;">
            ${context.camera.make ? `<div><strong>Make:</strong> ${context.camera.make}</div>` : ''}
            ${context.camera.model ? `<div><strong>Model:</strong> ${context.camera.model}</div>` : ''}
            ${context.camera.focal_length ? `<div><strong>Focal Length:</strong> ${context.camera.focal_length}</div>` : ''}
            ${context.camera.aperture ? `<div><strong>Aperture:</strong> ${context.camera.aperture}</div>` : ''}
            ${context.camera.iso ? `<div><strong>ISO:</strong> ${context.camera.iso}</div>` : ''}
            ${context.camera.shutter_speed ? `<div><strong>Shutter Speed:</strong> ${context.camera.shutter_speed}</div>` : ''}
          </div>
        </div>
        `;
      }
      
      infoSection.innerHTML = infoHTML;
      
      // Insert after engagement-expanded or at the beginning if it doesn't exist
      if (engagementExpanded) {
        engagementExpanded.parentNode.insertBefore(infoSection, engagementExpanded.nextSibling);
      } else {
        modalMeta.insertBefore(infoSection, modalMeta.firstChild);
      }
      
      // Set up camera info toggle
      const cameraToggle = infoSection.querySelector('.heirgapr-camera-info-toggle');
      if (cameraToggle) {
        cameraToggle.addEventListener('click', function(e) {
          e.preventDefault();
          const details = infoSection.querySelector('.heirgapr-camera-details');
          const isVisible = details.style.display !== 'none';
          
          details.style.display = isVisible ? 'none' : 'block';
          cameraToggle.textContent = isVisible ? 'Show Camera Info' : 'Hide Camera Info';
        });
      }

    }

    // Render the three field sections

    renderFieldSection('heirgapr-section-above', fields.above, context, values, isTrash);

    
    renderFieldSection('heirgapr-section-standard', fields.standard, context, values, isTrash);

    
    renderFieldSection('heirgapr-section-below', fields.below, context, values, isTrash);

    // Trigger hook for add-ons (e.g., custom fields) to render their own fields
    if (window.heirgapr && window.heirgapr.hooks) {
      window.heirgapr.hooks.doAction('heirgapr_modal_opened', { imageId: postId });
    }

    // Apply state class for edit vs read-only
    const formsContainer = document.getElementById('heirgapr-modal-meta');
    if (formsContainer) {
      formsContainer.classList.remove('heirgapr-modal-state-edit', 'heirgapr-modal-state-readonly');
      formsContainer.classList.add(context.is_edit ? 'heirgapr-modal-state-edit' : 'heirgapr-modal-state-readonly');

    } else {

    }

    // === BUTTON VISIBILITY CONTROL ===

    const modal = document.getElementById('heirgapr-modal');
    if (modal) {
      // Share button
      const shareBtn = modal.querySelector('#heirgapr-share');
      if (shareBtn) {
        shareBtn.style.display = (context.show_share_button && context.enable_sharing && !context.shares_paused) ? '' : 'none';

      }
      
      // Save button
      const saveBtn = modal.querySelector('#heirgapr-save');
      if (saveBtn) {
        saveBtn.style.display = context.show_save_button ? '' : 'none';

      }
      
      // Delete button
      const deleteBtn = modal.querySelector('#heirgapr-delete');
      if (deleteBtn) {
        deleteBtn.style.display = context.show_delete_button ? '' : 'none';

      }
      
      // Rotate button
      const rotateBtn = modal.querySelector('#heirgapr-rotate');
      if (rotateBtn) {
        rotateBtn.style.display = context.show_rotate_button ? '' : 'none';

      }
    }

    // Capture initial form state BEFORE attaching listeners
    captureInitialFormState();
    
    // Attach form listeners for save, delete, and other form actions
    attachFormChangeListeners();

    // Hide metadata loader now that rendering is complete
    if (metaLoader) {
      metaLoader.classList.remove('heirgapr-loading');
      
      // Clean up scroll listener
      if (metaLoader._scrollListener && metaLoader._metaForm) {
        metaLoader._metaForm.removeEventListener('scroll', metaLoader._scrollListener);
        delete metaLoader._scrollListener;
        delete metaLoader._metaForm;
      }
    }
    
  } catch (err) {



    showErrorModal('Failed to load modal data: ' + err.message);
  }
}

/**
 * Render a single field section (above, standard, or below)
 * 
 * @param {string} containerId - Element ID to render into
 * @param {Array} fields - Array of field definitions
 * @param {Object} context - Modal context (capabilities, settings, state)
 * @param {Object} values - Field values keyed by field_key
 * @param {boolean} isTrash - Whether in trash mode
 */
function renderFieldSection(containerId, fields, context, values, isTrash) {

  
  const container = document.getElementById(containerId);
  if (!container) {

    return;
  }

  // Clear existing content
  container.innerHTML = '';
  
  // Render each field
  fields.forEach((field, index) => {
    try {
      const value = values[field.field_key] || '';
      const isStaticField = field.is_static === true;
      


      // Determine if field is truly empty (including special handling for date objects)
      let isEmpty = !value || (Array.isArray(value) && value.length === 0);
      if (!isEmpty && field.type === 'date' && typeof value === 'object' && value !== null) {
        const hasYear = value.heirgapr_year && String(value.heirgapr_year).trim() !== '';
        const hasFullDate = value.heirgapr_date && String(value.heirgapr_date).trim() !== '';
        isEmpty = !hasYear && !hasFullDate;
      }

      // In read-only mode: respect hide_empty setting for ALL fields (not just non-static ones)
      // skip rendering if hide_empty is enabled and the field is empty
      if (!context.is_edit && context.hide_empty && isEmpty) {

        return;
      }

      // Render BOTH versions - CSS will toggle visibility based on .heirgapr-modal-state-edit/readonly parent class
      
      // For non-static fields, render the editable version (shown in edit mode, hidden in read-only)
      if (!isStaticField) {

        const editFieldHtml = renderEditField(field, value, context, isTrash);
        if (editFieldHtml) {
          container.appendChild(editFieldHtml);

        }
      }
      
      // Always render the static/read-only version (hidden in edit mode, shown in read-only)

      const staticFieldHtml = renderStaticField(field, value, context);
      if (staticFieldHtml) {
        container.appendChild(staticFieldHtml);

      } else {

      }
    } catch (err) {



      throw err; // Re-throw so parent can handle it
    }
  });
  

}

/**
 * Helper function to unescape common escaped characters in field values
 */
function unescapeValue(str) {
  if (!str) return str;
  return String(str)
    .replace(/\\'/g, "'")
    .replace(/\\"/g, '"')
    .replace(/\\\\/g, '\\')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&amp;/g, '&')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>');
}

/**
 * Helper function to add a hint/description to a field based on hint_layout setting
 * 
 * @param {HTMLElement} parentDiv - The field container to add hint to
 * @param {string} hintText - The hint/description text
 * @param {string} hintLayout - The layout mode: 'tooltip', 'below', or 'none'
 * @param {string} fieldKey - The field key (for unique tooltip IDs)
 */
function addFieldHint(parentDiv, hintText, hintLayout, fieldKey) {
  if (!hintText || hintLayout === 'none') {
    return;
  }

  // Unescape the hint text
  const cleanHint = unescapeValue(hintText);

  if (hintLayout === 'tooltip') {
    // Add a small "?" icon with tooltip
    const label = parentDiv.querySelector('label');
    if (label) {
      const tooltipIcon = document.createElement('span');
      tooltipIcon.className = 'heirgapr-hint-icon';
      tooltipIcon.textContent = '?';
      tooltipIcon.title = cleanHint;
      tooltipIcon.setAttribute('data-tooltip', cleanHint);
      tooltipIcon.setAttribute('aria-label', cleanHint);
      label.appendChild(tooltipIcon);
    }
  } else if (hintLayout === 'below') {
    // Add hint text below the field
    const hint = document.createElement('small');
    hint.className = 'heirgapr-field-hint';
    hint.textContent = cleanHint;
    parentDiv.appendChild(hint);
  }
}

/**
 * Create DOM element for an editable field
 * 
 * @param {Object} field - Field definition {field_key, label, type, options}
 * @param {*} value - Current field value
 * @param {Object} context - Modal context
 * @param {boolean} isTrash - Whether in trash mode
 * @returns {HTMLElement}
 */
function renderEditField(field, value, context, isTrash) {

  
  // Determine if this is a custom field (has field_id property from database)
  const isCustomField = field.field_id !== undefined;
  const inputIdPrefix = isCustomField ? 'heirgapr-custom-' : 'heirgapr-';
  
  // If no value provided and field has a default, use the default
  if ((value === undefined || value === null || value === '') && field.default_value) {
    value = field.default_value;
  }
  
  const div = document.createElement('div');
  div.id = `heirgapr-field-${field.field_key}`;
  div.className = 'heirgapr-field heirgapr-field-edit';

  const label = document.createElement('label');
  label.textContent = unescapeValue(field.label);
  div.appendChild(label);

  let input;

  switch (field.type) {
    case 'text':
      input = document.createElement('input');
      input.type = 'text';
      input.className = 'heirgapr-input';
      input.id = `${inputIdPrefix}${field.field_key}`;
      input.value = value || '';
      input.dataset.fieldKey = field.field_key;
      div.appendChild(input);
      break;

    case 'textarea':
      input = document.createElement('textarea');
      input.className = 'heirgapr-textarea';
      input.id = `${inputIdPrefix}${field.field_key}`;
      input.rows = 3;
      input.value = value || '';
      input.dataset.fieldKey = field.field_key;
      div.appendChild(input);
      break;

    case 'number':
      input = document.createElement('input');
      input.type = 'number';
      input.className = 'heirgapr-input';
      input.id = `${inputIdPrefix}${field.field_key}`;
      input.value = value || '';
      input.dataset.fieldKey = field.field_key;
      input.step = '1';
      input.placeholder = 'Enter a number';
      div.appendChild(input);
      break;

    case 'dropdown':
      input = document.createElement('select');
      input.className = 'heirgapr-select';
      input.id = `${inputIdPrefix}${field.field_key}`;
      input.dataset.fieldKey = field.field_key;
      
      // Add placeholder option for custom fields
      if (isCustomField) {
        const placeholderOption = document.createElement('option');
        placeholderOption.value = '';
        placeholderOption.textContent = '— Select an option —';
        placeholderOption.disabled = false;
        input.appendChild(placeholderOption);
      }
      
      // Options can be either an array or an object (key-value pairs)
      if (typeof field.options === 'object' && field.options !== null) {
        if (Array.isArray(field.options)) {

          // Array format
          field.options.forEach(opt => {
            const option = document.createElement('option');
            option.value = opt;
            option.textContent = unescapeValue(opt);

            if (option.value === value) {
              option.selected = true;

            }
            input.appendChild(option);
          });
        } else {

          // Object format (key-value pairs)
          Object.entries(field.options).forEach(([optValue, optLabel]) => {
            const option = document.createElement('option');
            option.value = optValue;
            option.textContent = unescapeValue(optLabel);

            // Compare as strings to handle both string and int IDs
            if (String(optValue) === String(value)) {
              option.selected = true;

            }
            input.appendChild(option);
          });
        }
      }
      
      div.appendChild(input);
      break;

    case 'date':
      // Special handling for date field with toggle between year-only and full-date modes
      
      // Handle both array/object form (from PHP) and string form (legacy/direct)
      let dateObj = {};
      if (typeof value === 'object' && value !== null) {
        dateObj = value;  // { heirgapr_date, heirgapr_year, heirgapr_full_date } - array or object
      } else {
        // Legacy: just a string value (full date YYYY-MM-DD)
        dateObj = { heirgapr_date: value || '', heirgapr_year: '', heirgapr_full_date: 0 };
      }
      
      // Determine if we're in full date mode based on the flag or format
      const isFullDateMode = dateObj.heirgapr_full_date === 1 || (dateObj.heirgapr_date && /^\d{4}-\d{2}-\d{2}$/.test(dateObj.heirgapr_date));
      
      // Create tabs for mode selection
      const dateTabs = document.createElement('div');
      dateTabs.className = 'heirgapr-date-tabs';
      
      const tabYear = document.createElement('button');
      tabYear.type = 'button';
      tabYear.className = 'heirgapr-date-tab' + (isFullDateMode ? '' : ' heirgapr-date-tab-active');
      tabYear.id = `heirgapr-date-tab-year-${field.field_key}`;
      tabYear.textContent = '📅 Year Only';
      tabYear.dataset.mode = 'year';
      
      const tabFull = document.createElement('button');
      tabFull.type = 'button';
      tabFull.className = 'heirgapr-date-tab' + (isFullDateMode ? ' heirgapr-date-tab-active' : '');
      tabFull.id = `heirgapr-date-tab-full-${field.field_key}`;
      tabFull.textContent = '📅 Full Date';
      tabFull.dataset.mode = 'full';
      
      dateTabs.appendChild(tabYear);
      dateTabs.appendChild(tabFull);
      div.appendChild(dateTabs);
      
      // Create year-only section
      const yearSection = document.createElement('div');
      yearSection.id = `heirgapr-date-year-section-${field.field_key}`;
      yearSection.className = 'heirgapr-date-section' + (isFullDateMode ? '' : ' heirgapr-visible');
      
      const yearInput = document.createElement('input');
      yearInput.type = 'number';
      yearInput.className = 'heirgapr-input';
      yearInput.id = `${inputIdPrefix}${field.field_key}`;
      yearInput.placeholder = 'Year';
      yearInput.dataset.fieldKey = field.field_key;
      yearInput.inputMode = 'numeric';
      
      // If in year-only mode or no value, use value directly. If full date, extract year
      // Set year input value - use heirgapr_year for year-only mode, or extract from full date
      if (isFullDateMode && dateObj.heirgapr_date) {
        yearInput.value = dateObj.heirgapr_date.split('-')[0];
      } else if (dateObj.heirgapr_year) {
        yearInput.value = dateObj.heirgapr_year;
      } else {
        yearInput.value = '';
      }
      
      yearSection.appendChild(yearInput);
      
      div.appendChild(yearSection);

      // Create full-date section
      const fullSection = document.createElement('div');
      fullSection.id = `heirgapr-date-full-section-${field.field_key}`;
      fullSection.className = 'heirgapr-date-section' + (isFullDateMode ? ' heirgapr-visible' : '');
      
      const fullInput = document.createElement('input');
      fullInput.type = 'date';
      fullInput.className = 'heirgapr-input';
      fullInput.id = `${inputIdPrefix}${field.field_key}-full`;
      fullInput.dataset.fieldKey = field.field_key;
      fullInput.value = dateObj.heirgapr_date && isFullDateMode ? dateObj.heirgapr_date : '';
      
      fullSection.appendChild(fullInput);

      div.appendChild(fullSection);

      // Attach toggle handlers
      tabYear.addEventListener('click', (e) => {
        e.preventDefault();
        yearSection.classList.add('heirgapr-visible');
        fullSection.classList.remove('heirgapr-visible');
        tabYear.classList.add('heirgapr-date-tab-active');
        tabFull.classList.remove('heirgapr-date-tab-active');
      });
      
      tabFull.addEventListener('click', (e) => {
        e.preventDefault();
        yearSection.classList.remove('heirgapr-visible');
        fullSection.classList.add('heirgapr-visible');
        tabFull.classList.add('heirgapr-date-tab-active');
        tabYear.classList.remove('heirgapr-date-tab-active');
      });
      
      // Sync year value when full date input changes
      fullInput.addEventListener('change', () => {
        if (fullInput.value) {
          const parts = fullInput.value.split('-');
          yearInput.value = parts[0];
        }
      });
      
      break;

    case 'taxonomy':
      // Display as text with Edit button
      const span = document.createElement('span');
      span.className = 'heirgapr-taxonomy-text';
      span.id = `${inputIdPrefix}${field.field_key}-text`;
      
      if (Array.isArray(value) && value.length > 0) {
        span.textContent = value.join(', ');
      } else {
        span.innerHTML = '<em class="heirgapr-empty-text">None</em>';
      }
      
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'heirgapr-btn-secondary heirgapr-btn-small';
      btn.id = `heirgapr-edit-${field.field_key}-btn`;
      btn.textContent = 'Edit';
      
      div.appendChild(span);
      div.appendChild(btn);
      break;

    case 'checkbox':
      input = document.createElement('input');
      input.type = 'checkbox';
      input.className = 'heirgapr-checkbox';
      input.id = `${inputIdPrefix}${field.field_key}`;
      input.dataset.fieldKey = field.field_key;
      input.value = '1';
      // Set checked if value is 1 or '1' (treat 0, '', null, undefined as unchecked)
      input.checked = value === 1 || value === '1' ? true : false;
      div.appendChild(input);
      break;

    default:
      input = document.createElement('input');
      input.type = 'text';
      input.className = 'heirgapr-input';
      input.id = `heirgapr-${field.field_key}`;
      input.value = value || '';
      input.dataset.fieldKey = field.field_key;
      div.appendChild(input);
  }

  // Add hint/description if present
  if (field.description) {
    addFieldHint(div, field.description, context.hint_layout, field.field_key);
  }

  return div;
}

/**
 * Create DOM element for a static/read-only field
 * 
 * @param {Object} field - Field definition {field_key, label, type, options}
 * @param {*} value - Current field value
 * @returns {HTMLElement}
 */
function renderStaticField(field, value, context = {}) {
  const div = document.createElement('div');
  div.id = `heirgapr-field-${field.field_key}-static`;
  div.className = 'heirgapr-field heirgapr-field-static';
  
  // Only add heirgapr-field-locked-static if this is actually a static/locked field
  if (field.is_static === true) {
    div.classList.add('heirgapr-field-locked-static');
  }

  // Add empty class if no value (AND only if hide_empty setting is enabled)
  let isEmpty = !value || (Array.isArray(value) && value.length === 0);
  
  // Special check for date field objects - they're "empty" if no year and no full date
  if (!isEmpty && field.type === 'date' && typeof value === 'object' && value !== null) {
    const hasYear = value.heirgapr_year && String(value.heirgapr_year).trim() !== '';
    const hasFullDate = value.heirgapr_date && String(value.heirgapr_date).trim() !== '';
    isEmpty = !hasYear && !hasFullDate;
  }
  
  // Only add the hide class if hide_empty is actually enabled in the context
  if (isEmpty && context.hide_empty) {
    div.classList.add('heirgapr-field-empty');
  }

  const label = document.createElement('label');
  label.textContent = field.label;
  div.appendChild(label);

  const valueDiv = document.createElement('div');
  valueDiv.className = 'heirgapr-field-value';

  if (field.type === 'textarea') {
    // Preserve line breaks
    if (value) {
      valueDiv.innerHTML = value.replace(/\n/g, '<br>');
    } else {
      valueDiv.textContent = '—';
    }
  } else if (field.type === 'taxonomy') {
    // Display as comma-separated list
    if (Array.isArray(value) && value.length > 0) {
      valueDiv.textContent = value.join(', ');
    } else {
      valueDiv.textContent = '—';
    }
  } else if (field.type === 'dropdown') {
    // For dropdowns, convert ID to label
    if (value && field.options && field.options[String(value)]) {
      valueDiv.textContent = field.options[String(value)];
    } else if (value) {
      // Fallback if no matching option found
      valueDiv.textContent = value;
    } else {
      valueDiv.textContent = '—';
    }
  } else if (field.type === 'date') {
    // Smart date display: show full date or year only based on mode flag
    if (typeof value === 'object' && value !== null) {
      const isFullDateMode = value.heirgapr_full_date === 1 || value.heirgapr_full_date === '1';
      const displayValue = isFullDateMode && value.heirgapr_date ? value.heirgapr_date : (value.heirgapr_year || '');
      valueDiv.textContent = displayValue || '—';
    } else if (value) {
      valueDiv.textContent = value;
    } else {
      valueDiv.textContent = '—';
    }
  } else if (field.type === 'checkbox') {
    // Display checkbox as checked/unchecked symbol
    valueDiv.textContent = (value === 1 || value === '1') ? '✓ Checked' : '☐ Unchecked';
  } else {
    // Default: display as text
    valueDiv.textContent = value || '—';
  }

  div.appendChild(valueDiv);
  
  // Add hint/description if present
  if (field.description) {
    addFieldHint(div, field.description, context.hint_layout, field.field_key);
  }
  
  return div;
}

/**
 * Global function to open modal and render for specific image
 * Called when user clicks an image in the grid
 * 
 * @param {number} postId - The post ID of the heirloom_image
 */
window.openImageModal = async function(postId) {
  const modal = document.getElementById('heirgapr-modal');
  if (!modal) {

    return;
  }

  // Store current image ID for arrow navigation
  window.currentImageId = postId;

  // Show loading state
  const loader = document.getElementById('heirgapr-modal-loader');
  if (loader) {
    loader.style.display = '';
  }

  // Load and render modal data
  await renderModalFromEndpoint(postId, false);

  // Hide loader
  if (loader) {
    loader.style.display = 'none';
  }

  // Make modal visible
  modal.classList.add('show');
  modal.setAttribute('aria-hidden', 'false');
};

/**
 * Navigate to next/previous image in modal using arrows
 * 
 * @param {string} direction - 'next' or 'prev'
 */
window.navigateModalImage = async function(direction) {
  const grid = document.getElementById('heirgapr-grid');
  if (!grid) return;

  const items = Array.from(grid.querySelectorAll('[data-image-id]'));
  const currentId = window.currentImageId;
  
  const currentIndex = items.findIndex(item => parseInt(item.dataset.imageId) === currentId);
  if (currentIndex === -1) return;

  let nextIndex;
  if (direction === 'next') {
    nextIndex = (currentIndex + 1) % items.length;
  } else {
    nextIndex = (currentIndex - 1 + items.length) % items.length;
  }

  const nextId = parseInt(items[nextIndex].dataset.imageId);
  
  // Update modal with new image
  window.currentImageId = nextId;
  const loader = document.getElementById('heirgapr-modal-loader');
  
  if (loader) loader.style.display = '';
  await renderModalFromEndpoint(nextId, false);
  if (loader) loader.style.display = 'none';
};

  // removeAllShares is now defined in global scope (outside DOMContentLoaded)

});

// ============================================
// INITIALIZE UPLOAD HANDLERS IMMEDIATELY
// ============================================
// This runs outside DOMContentLoaded so it fires even though gallery.js loads in the footer
function initializeUploadHandlers() {
  const dropzone = document.getElementById('heirgapr-dropzone');
  const fileInput = document.getElementById('heirgapr-file-input');
  
  if (!dropzone || !fileInput) {
    return;
  }
  
  dropzone.addEventListener('click', () => {
    fileInput.click();
  });
  
  dropzone.addEventListener('dragover', (e) => {
    e.preventDefault();
    dropzone.style.borderColor = '#f59e0b';
    dropzone.style.backgroundColor = '#fef3c7';
  });
  
  dropzone.addEventListener('dragleave', () => {
    dropzone.style.borderColor = '#d1d5db';
    dropzone.style.backgroundColor = 'transparent';
  });
  
  dropzone.addEventListener('drop', (e) => {
    e.preventDefault();
    dropzone.style.borderColor = '#d1d5db';
    dropzone.style.backgroundColor = 'transparent';
    handleUploadFiles(e.dataTransfer.files);
  });
  
  fileInput.addEventListener('change', (e) => {
    handleUploadFiles(e.target.files);
  });
}

// Initialize upload destination selector
function initializeUploadDestination() {
  const destinationCollectionSelect = document.getElementById('heirgapr-destination-collection');
  const destinationAlbumSelect = document.getElementById('heirgapr-destination-album');
  
  if (!destinationCollectionSelect || !destinationAlbumSelect) {
    return;
  }

  (async () => {
    try {

      // Load default destination
      const defaultsRes = await ajax('heirgapr_get_upload_destination_defaults', {});
      
      if (!defaultsRes.success) {
        destinationCollectionSelect.innerHTML = '<option value="">Error loading defaults</option>';
        destinationAlbumSelect.innerHTML = '<option value="">Error</option>';
        return;
      }

      const defaults = defaultsRes.data;
      const isRestricted = defaults.is_restricted;

      // Populate blurb based on restriction status
      const blurbElement = document.getElementById('heirgapr-destination-blurb');
      if (blurbElement) {
        if (isRestricted) {
          blurbElement.textContent = 'Select a collection and album to organize your photos.';
        } else {
          blurbElement.textContent = 'Select a collection and album to organize your photos, or leave the collection empty to add them to Unorganized Photos.';
        }
      }

      // Load collections
      const collectionsRes = await ajax('heirgapr_get_upload_collections', {});
      
      if (!collectionsRes.success) {
        destinationCollectionSelect.innerHTML = '<option value="">Error loading collections</option>';
        return;
      }

      const collections = collectionsRes.data.collections || [];

      // Populate collection dropdown
      destinationCollectionSelect.innerHTML = '';
      
      if (!isRestricted) {
        // Unrestricted users: show option for unorganized pile
        const unorgOption = document.createElement('option');
        unorgOption.value = '';
        unorgOption.textContent = 'Unorganized Photos';
        destinationCollectionSelect.appendChild(unorgOption);
      }

      collections.forEach(col => {
        const option = document.createElement('option');
        option.value = col.id;
        option.textContent = col.name;
        destinationCollectionSelect.appendChild(option);
      });


      // Set default collection
      if (defaults.collection_id) {
        destinationCollectionSelect.value = defaults.collection_id;
        // Load albums for default collection
        await loadUploadAlbumsForCollection(defaults.collection_id, defaults.album_id);
      } else if (isRestricted && collections.length > 0) {
        // Restricted user with no default? Shouldn't happen, but set first collection
        destinationCollectionSelect.value = collections[0].id;
        await loadUploadAlbumsForCollection(collections[0].id, defaults.album_id);
      } else {
        // Unrestricted user - leave unorganized selected, show No Album option
        destinationAlbumSelect.innerHTML = '';
        const noAlbumOption = document.createElement('option');
        noAlbumOption.value = '';
        noAlbumOption.textContent = '↑ No Album';
        noAlbumOption.title = 'Upload to Unorganized Photos';
        destinationAlbumSelect.appendChild(noAlbumOption);
      }

      // Handle collection change
      destinationCollectionSelect.addEventListener('change', async (e) => {
        const collectionId = e.target.value;
        if (collectionId) {
          await loadUploadAlbumsForCollection(collectionId);
        } else {
          // Unorganized pile selected
          destinationAlbumSelect.innerHTML = '';
          const noAlbumOption = document.createElement('option');
          noAlbumOption.value = '';
          noAlbumOption.textContent = '↑ No Album';
          noAlbumOption.title = 'Upload to Unorganized Photos';
          destinationAlbumSelect.appendChild(noAlbumOption);
        }
      });

    } catch (err) {
      destinationCollectionSelect.innerHTML = '<option value="">Error: ' + err.message + '</option>';
    }
  })();
}

// Setup event listeners once (called only once at module init)
function setupUploadDestinationListeners() {
  // Only attach listeners once to avoid accumulation
  document.addEventListener('heirloom:collectionAdded', () => {
    initializeUploadDestination();
  });
  document.addEventListener('heirloom:collectionUpdated', () => {
    initializeUploadDestination();
  });
  document.addEventListener('heirloom:collectionDeleted', () => {
    initializeUploadDestination();
  });
  document.addEventListener('heirloom:albumAdded', () => {
    initializeUploadDestination();
  });
  document.addEventListener('heirloom:albumUpdated', () => {
    initializeUploadDestination();
  });
  document.addEventListener('heirloom:albumDeleted', () => {
    initializeUploadDestination();
  });
}

// Load albums for a collection
async function loadUploadAlbumsForCollection(collectionId, defaultAlbumId = null) {
  const destinationAlbumSelect = document.getElementById('heirgapr-destination-album');
  if (!destinationAlbumSelect) return;

  try {
    const albumsRes = await ajax('heirgapr_get_upload_albums', { collection_id: collectionId });
    
    if (!albumsRes.success) {
      destinationAlbumSelect.innerHTML = '<option value="">Error loading albums</option>';
      return;
    }

    const albums = albumsRes.data.albums || [];
    
    destinationAlbumSelect.innerHTML = '';

    // Sort albums: collection uploads album first, then regular albums
    const uploadsAlbum = albums.find(a => a.is_collection_uploads);
    const regularAlbums = albums.filter(a => !a.is_collection_uploads);
    const sortedAlbums = uploadsAlbum ? [uploadsAlbum, ...regularAlbums] : albums;

    sortedAlbums.forEach(album => {
      const option = document.createElement('option');
      option.value = album.id;
      // Add arrow indicator for collection uploads albums
      // Show "Unorganized Photos" for unorganized albums, hide the collection ID
      let displayName;
      if (album.is_collection_uploads) {
        displayName = '↑ No Album';
      } else if (album.is_unorganized) {
        displayName = 'Unorganized Photos';
      } else {
        displayName = album.name;
      }
      option.textContent = displayName;
      if (album.is_collection_uploads) {
        option.title = 'Upload to collection without assigning to an album';
      }
      destinationAlbumSelect.appendChild(option);
    });


    // Set default album if provided
    if (defaultAlbumId) {
      destinationAlbumSelect.value = defaultAlbumId;
    } else if (uploadsAlbum) {
      // Default to uploads album (No Album option)
      destinationAlbumSelect.value = uploadsAlbum.id;
    } else if (sortedAlbums.length > 0) {
      // Fallback to first album if no uploads album
      destinationAlbumSelect.value = sortedAlbums[0].id;
    }
  } catch (err) {
    destinationAlbumSelect.innerHTML = '<option value="">Error: ' + err.message + '</option>';
  }
}

// Global upload queue
window.uploadQueue = window.uploadQueue || [];

// Handle file selection
function handleUploadFiles(files) {
  if (!window.handleFileSelection) {
    console.error('[Upload] handleFileSelection not yet defined');
    return;
  }
  window.handleFileSelection(files);
}

// Initialize immediately
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', () => {
    initializeUploadHandlers();
    setupUploadDestinationListeners();  // Set up listeners once
    initializeUploadDestination();      // Then load the UI
  });
} else {
  // DOMContentLoaded already fired
  initializeUploadHandlers();
  setupUploadDestinationListeners();  // Set up listeners once
  initializeUploadDestination();      // Then load the UI
}

// Expose getUploadDestination globally
window.getUploadDestination = function() {
  const collectionId = document.getElementById('heirgapr-destination-collection')?.value || '';
  const albumId = document.getElementById('heirgapr-destination-album')?.value || '';
  return {
    collection_id: collectionId,
    album_id: albumId
  };
};

// ===== TOGGLE DETAILS BUTTON (GLOBAL SCOPE - OUTSIDE DOMContentLoaded) =====


// ===== SHARING TAB INITIALIZATION (GLOBAL SCOPE - OUTSIDE DOMContentLoaded) =====


// Define share action functions in global scope FIRST (before initializeShares)
window.pauseAllShares = function() {
  showConfirmModal(
    'Disable Sharing',
    'Sharing will be disabled. Existing share links will not be accessible.',
    () => {
      ajax('heirgapr_toggle_sharing', { enabled: 0 })
        .then(res => {
          if (res.success) {
            showToast('Sharing disabled', 'success');
            const banner = document.getElementById('heirgapr-sharing-disabled-banner');
            const toggle = document.getElementById('heirgapr-sharing-toggle');
            if (banner) banner.classList.remove('heirgapr-sharing-enabled');
            if (toggle) toggle.checked = false;
            loadSharesForDashboard();
          } else {
            showToast(res.data?.message || 'Error disabling sharing', 'error');
          }
        })
        .catch(err => {
          console.error('[Shares] Error disabling sharing:', err);
          showToast('Error disabling sharing', 'error');
        });
    },
    'Disable',
    'Cancel',
    'btn-warning'
  );
};

window.unpauseAllShares = function() {
  showConfirmModal(
    'Enable Sharing',
    'Sharing will be enabled. You can create and manage share links again.',
    () => {
      ajax('heirgapr_toggle_sharing', { enabled: 1 })
        .then(res => {
          if (res.success) {
            showToast('Sharing enabled', 'success');
            const banner = document.getElementById('heirgapr-sharing-disabled-banner');
            const toggle = document.getElementById('heirgapr-sharing-toggle');
            if (banner) banner.classList.add('heirgapr-sharing-enabled');
            if (toggle) toggle.checked = true;
            loadSharesForDashboard();
          } else {
            showToast(res.data?.message || 'Error enabling sharing', 'error');
          }
        })
        .catch(err => {
          console.error('[Shares] Error enabling sharing:', err);
          showToast('Error enabling sharing', 'error');
        });
    },
    'Enable',
    'Cancel',
    'btn-info'
  );
};

window.removeAllShares = function() {
  showConfirmModal(
    'Permanently Remove All Shares',
    'This action cannot be undone. All current share links will become invalid.<br><br><strong>⚠️ Are you absolutely sure?</strong>',
    () => {
      ajax('heirgapr_remove_all_shares', {})
        .then(res => {
          if (res.success) {
            showToast('All shares removed', 'success');
            loadSharesForDashboard();
          } else {
            showToast(res.data?.message || 'Error removing shares', 'error');
          }
        })
        .catch(err => {
          console.error('[Shares] Error removing shares:', err);
          showToast('Error removing shares', 'error');
        });
    },
    'Delete All Shares',
    'Cancel',
    'btn-danger',
    '🗑'
  );
};

function initializeShares() {
  // Attach click listener to sharing tab
  const sharingTab = document.getElementById('sharing-tab');
  if (sharingTab) {
    sharingTab.addEventListener('click', window.loadSharesForDashboard);
  }
  
  // Setup sharing toggle input
  const sharingToggle = document.getElementById('heirgapr-sharing-toggle');
  if (sharingToggle) {
    sharingToggle.addEventListener('change', function(e) {
      const enabled = this.checked;
      
      // Update toggle text
      const toggleText = document.getElementById('heirgapr-sharing-toggle-text');
      if (toggleText) {
        toggleText.textContent = enabled ? 'Disable Sharing' : 'Enable Sharing';
      }
      
      // Update banner state immediately (optimistic UI)
      const banner = document.getElementById('heirgapr-sharing-disabled-banner');
      if (banner) {
        banner.classList.toggle('heirgapr-sharing-enabled', enabled);
      }
      
      // Update heirgaprDashboard state
      if (typeof heirgaprDashboard !== 'undefined') {
        heirgaprDashboard.sharingEnabled = enabled;
      }
      
      // Update share button visibility in Organize Library
      window.updateShareButtonVisibility();
      
      // Sync with settings checkbox in dashboard
      const settingsCheckbox = document.getElementById('heirgapr-enable-sharing');
      if (settingsCheckbox) {
        settingsCheckbox.checked = enabled;
      }
      
      // Send to backend (convert to 1/0 for proper FormData handling)
      ajax('heirgapr_toggle_sharing', { enabled: enabled ? 1 : 0 })
        .then(res => {
          if (!res.success) {
            // Revert on failure
            this.checked = !enabled;
            if (toggleText) {
              toggleText.textContent = !enabled ? 'Disable Sharing' : 'Enable Sharing';
            }
            if (banner) {
              banner.classList.toggle('heirgapr-sharing-enabled', !enabled);
            }
            if (typeof heirgaprDashboard !== 'undefined') {
              heirgaprDashboard.sharingEnabled = !enabled;
            }
            window.updateShareButtonVisibility();
            if (settingsCheckbox) {
              settingsCheckbox.checked = !enabled;
            }
            showToast(res.data?.message || 'Error toggling sharing', 'error');
          }
        })
        .catch(err => {
          this.checked = !enabled;
          if (toggleText) {
            toggleText.textContent = !enabled ? 'Disable Sharing' : 'Enable Sharing';
          }
          if (banner) {
            banner.classList.toggle('heirgapr-sharing-enabled', !enabled);
          }
          if (typeof heirgaprDashboard !== 'undefined') {
            heirgaprDashboard.sharingEnabled = !enabled;
          }
          window.updateShareButtonVisibility();
          if (settingsCheckbox) {
            settingsCheckbox.checked = !enabled;
          }
          showToast('Error toggling sharing', 'error');
        });
    });
  }
  
  // Delegate click handler for disabled share buttons
  document.addEventListener('click', function(e) {
    if (e.target.closest('.heirgapr-share-btn-disabled')) {
      e.preventDefault();
      e.stopPropagation();
      showConfirmModal(
        'Sharing Disabled',
        'Sharing is currently disabled. Enable it in the Shares section to create and manage share links.',
        null,
        'OK',
        null,
        'btn-warning'
      );
    }
  }, true);
  
  // Load shares on page load
  const sharesContainer = document.getElementById('heirgapr-shares-container');
  if (sharesContainer) {
    window.checkSharesPausedStatus();
    window.loadSharesForDashboard();
  }
  
  // Setup shares pagination button listeners
  const prevBtn = document.getElementById('heirgapr-shares-prev-page');
  const nextBtn = document.getElementById('heirgapr-shares-next-page');
  
  if (prevBtn) {
    prevBtn.addEventListener('click', function() {
      if (window.sharesPaginationState && window.sharesPaginationState.currentPage > 1) {
        window.loadSharesForDashboard(window.sharesPaginationState.currentPage - 1);
        setTimeout(() => {
          document.getElementById('heirgapr-shares-container').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 100);
      }
    });
  }
  
  if (nextBtn) {
    nextBtn.addEventListener('click', function() {
      if (window.sharesPaginationState && window.sharesPaginationState.currentPage < window.sharesPaginationState.totalPages) {
        window.loadSharesForDashboard(window.sharesPaginationState.currentPage + 1);
        setTimeout(() => {
          document.getElementById('heirgapr-shares-container').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 100);
      }
    });
  }
  
  // Initialize share action buttons
  const pauseAllBtn = document.getElementById('heirgapr-pause-all-shares-btn');
  const unpauseAllBtn = document.getElementById('heirgapr-unpause-all-shares-btn');
  const removeAllBtn = document.getElementById('heirgapr-remove-all-shares-btn');
  
  // Set initial button state based on sharesPaused flag from server
  const sharesPaused = heirgaprDashboard?.sharesPaused || false;
  
  if (pauseAllBtn && unpauseAllBtn) {
    if (sharesPaused) {
      // Shares are paused - show Resume button, hide Pause button
      pauseAllBtn.style.display = 'none';
      unpauseAllBtn.style.display = 'inline-block';
    } else {
      // Shares are not paused - show Pause button, hide Resume button
      pauseAllBtn.style.display = 'inline-block';
      unpauseAllBtn.style.display = 'none';
    }
  }
  
  if (pauseAllBtn) {
    pauseAllBtn.addEventListener('click', (e) => {
      e.preventDefault();
      window.pauseAllShares();
    });
  }
  if (unpauseAllBtn) {
    unpauseAllBtn.addEventListener('click', (e) => {
      e.preventDefault();
      window.unpauseAllShares();
    });
  }
  if (removeAllBtn) {
    removeAllBtn.addEventListener('click', (e) => {
      e.preventDefault();
      window.removeAllShares();
    });
  }
}

// Initialize when DOMContentLoaded fires
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initializeShares);
} else {
  initializeShares();
}

document.addEventListener('click', (e) => {
  const btn = e.target.closest('#heirgapr-toggle-details');
  if (!btn) return;
  
  const importLog = document.getElementById('heirgapr-import-log');
  if (!importLog) {
    return;
  }
  
  const isHidden = importLog.classList.contains('heirgapr-hidden');
  
  if (isHidden) {
    importLog.classList.remove('heirgapr-hidden');
    importLog.classList.add('heirgapr-is-visible');
    btn.textContent = 'Hide Details';
  } else {
    importLog.classList.add('heirgapr-hidden');
    importLog.classList.remove('heirgapr-is-visible');
    btn.textContent = 'Show Details';
  }
});
