/**
 * Heirloom Dashboard - Main Script
 * Handles dashboard UI interactions including user management, settings,
 * albums/people management, and export functionality.
 * 
 * Depends on: gallery.js (for ajax(), showToast(), showConfirmModal(), heirgaprDashboard global)
 */

(function() {
  'use strict';

  // Store standard fields config for reset callback
  let standardFieldsConfig = {};
  let defaultFieldVisibility = {};

  /**
   * Format user display name - show user_login (WordPress username) or fallback to email
   * @param {object} user - User object with user_name, user_email properties
   * @returns {string} Formatted display name
   */
  function formatUserDisplayName(user) {
    if (!user) return 'Unknown User';
    
    // Display user_name (WordPress login) first, fallback to user_email
    return user.user_name || user.user_email || 'Unknown User';
  }

  /**
   * Escape HTML for safe display
   */
  function escapeHtml(text) {
    const map = {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;'
    };
    return text.replace(/[&<>]/g, m => map[m]);
  }

  /**
   * Normalize PHP array - handles both JavaScript arrays and PHP-serialized objects
   * @param {*} value - Value to normalize
   * @param {string} field - Field name for error message
   * @returns {array} Normalized array
   */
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

  /**
   * Extract and validate albums from AJAX response
   * @param {object} response - AJAX response object
   * @returns {array} Array of valid album objects
   */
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

  /**
   * Dispatch a custom event to notify other sections of data changes
   * This allows the Upload section to refresh when collections/albums change
   */
  function dispatchDataChangeEvent(eventName) {
    const event = new CustomEvent(`heirloom:${eventName}`, {
      detail: { timestamp: Date.now() },
      bubbles: true
    });
    document.dispatchEvent(event);
  }

  // ========================================
  // ANALYTICS (Pro Only)
  // ========================================

  /**
   * Check if analytics cache is stale (> 1 hour)
   * If stale, trigger async refresh in background
   * This runs on Gallery Manager page load
   */
  function checkAndRefreshAnalyticsIfStale() {
    const lastUpdatedTimestamp = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsLastUpdated) 
      ? heirgaprDashboard.analyticsLastUpdated 
      : null;
    
    // If no timestamp exists, analytics have never been loaded - this is first load, force refresh
    if (!lastUpdatedTimestamp) {
      return { shouldForceRefresh: true };
    }
    
    const now = Math.floor(Date.now() / 1000);
    const secondsAgo = now - lastUpdatedTimestamp;
    const oneHourInSeconds = 3600;
    
    // Only return true if cache is actually stale (more than 1 hour old)
    if (secondsAgo > oneHourInSeconds) {
      // Cache is stale - signal that refresh is needed
      return { shouldForceRefresh: true };
    } else {
      // Cache is fresh - signal that no refresh needed
      return { shouldForceRefresh: false };
    }
  }

  /**
   * Initialize analytics dashboard
   */
  function initializeAnalytics() {
    const analyticsPanel = document.getElementById('analytics-panel');
    if (!analyticsPanel) {
      return;
    }
    
    // Check if cache is stale and determine whether to force refresh
    const cacheStatus = checkAndRefreshAnalyticsIfStale();
    
    // Display last updated timestamp (use current value, don't reload yet)
    displayAnalyticsLastUpdated();
    
    // Load analytics when tab becomes visible
    const analyticsTab = document.querySelector('[data-heirloom-target="#analytics-panel"]');
    if (analyticsTab) {
      analyticsTab.addEventListener('click', () => {
        // Just display/recalculate the timestamp, don't reload data
        // (Data was already loaded on page init with cache check)
        displayAnalyticsLastUpdated();
      });
      // Also listen for Bootstrap tab shown event (fires when tab is shown via any method)
      analyticsPanel.addEventListener('show.bs.tab', () => {
        displayAnalyticsLastUpdated();
      });
    }
    
    // ALWAYS load analytics data on page init
    // If cache is stale (>1hr), force refresh to recalculate
    // If cache is fresh (<1hr), load without forcing refresh (uses cached calculations)
    loadAllAnalyticsData(cacheStatus.shouldForceRefresh);
    
    // Set up summary stats timeframe buttons
    document.querySelectorAll('.heirgapr-summary-timeframe-btn').forEach(btn => {
      btn.addEventListener('click', (e) => {
        const timeframe = e.target.dataset.timeframe;
        displayAnalyticsSummary(timeframe);
      });
    });
    
    // ==========================================
    // ANALYTICS SUBTABS - Tabs within Analytics
    // ==========================================
    const analyticsTabClickHandler = (e) => {
      // Look for analytics tab buttons
      const button = e.target.closest('.heirgapr-analytics-tab-nav [data-heirloom-toggle="analytics-tab"]');
      
      if (!button) {
        return;
      }
      
      e.preventDefault();
      
      // Get target panel ID
      const targetSelector = button.getAttribute('data-heirloom-target');
      if (!targetSelector) {
        return;
      }
      
      const targetPanel = document.querySelector(targetSelector);
      if (!targetPanel) {
        return;
      }
      
      // Remove active class from all analytics tab buttons
      const allButtons = document.querySelectorAll('.heirgapr-analytics-tab-nav [data-heirloom-toggle="analytics-tab"]');
      allButtons.forEach(btn => btn.classList.remove('active'));
      
      // Add active class to clicked button
      button.classList.add('active');
      
      // Hide all analytics tab panes
      const allPanes = document.querySelectorAll('.heirgapr-analytics-tab-pane');
      allPanes.forEach(pane => {
        pane.classList.remove('active');
        pane.style.display = 'none';
      });
      
      // Show target panel
      targetPanel.classList.add('active');
      targetPanel.style.display = 'block';
      
      // Update the timestamp display when switching tabs
      displayAnalyticsLastUpdated();
    };
    
    document.addEventListener('click', analyticsTabClickHandler, false);
  }

  /**
   * Display analytics last updated timestamp with clickable refresh icon
   */
  function displayAnalyticsLastUpdated() {
    const containers = document.querySelectorAll('[data-analytics-last-updated-container]');
    if (containers.length === 0) return;
    
    const lastUpdatedTimestamp = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsLastUpdated) 
      ? heirgaprDashboard.analyticsLastUpdated 
      : null;
    
    let html = '';
    if (lastUpdatedTimestamp) {
      // Convert Unix timestamp (seconds) to milliseconds for JavaScript Date
      const date = new Date(lastUpdatedTimestamp * 1000);
      const timeAgo = formatTimeAgo(date);
      html = `Last updated: ${timeAgo} <span class="heirgapr-analytics-refresh-icon" style="cursor: pointer; margin-left: 8px; opacity: 0.7; display: inline-block;" title="Click to refresh analytics">🔄</span>`;
    } else {
      html = `Analytics never updated <span class="heirgapr-analytics-refresh-icon" style="cursor: pointer; margin-left: 8px; opacity: 0.7; display: inline-block;" title="Click to refresh analytics">🔄</span>`;
    }
    
    // Populate all three containers
    containers.forEach(container => {
      container.innerHTML = html;
      
      // Attach click handler to refresh icon
      const icon = container.querySelector('.heirgapr-analytics-refresh-icon');
      if (icon) {
        icon.addEventListener('click', (e) => {
          e.stopPropagation();
          
          // Show loading state on this specific icon
          icon.classList.add('loading');
          icon.style.pointerEvents = 'none';
          
          // Force refresh all analytics data (images, albums, users)
          loadAllAnalyticsData(true);
          
          // Restore icon state after refresh completes
          setTimeout(() => {
            icon.classList.remove('loading');
            icon.style.pointerEvents = 'auto';
          }, 500);
        });
      }
    });
  }

  /**
   * Format a date as relative time (e.g., "2 minutes ago", "1 hour ago")
   */
  function formatTimeAgo(date) {
    const now = new Date();
    const secondsAgo = Math.floor((now - date) / 1000);
    
    if (secondsAgo < 60) return `${secondsAgo} second${secondsAgo !== 1 ? 's' : ''} ago`;
    
    const minutesAgo = Math.floor(secondsAgo / 60);
    if (minutesAgo < 60) return `${minutesAgo} minute${minutesAgo !== 1 ? 's' : ''} ago`;
    
    const hoursAgo = Math.floor(minutesAgo / 60);
    if (hoursAgo < 24) return `${hoursAgo} hour${hoursAgo !== 1 ? 's' : ''} ago`;
    
    const daysAgo = Math.floor(hoursAgo / 24);
    return `${daysAgo} day${daysAgo !== 1 ? 's' : ''} ago`;
  }

  /**
   * Display last updated timestamp for analytics
   * NOTE: DUPLICATE FUNCTION - COMMENTED OUT
   * The first displayAnalyticsLastUpdated() (lines 181-220) is the active version
   * This simplified version was left from refactoring but overwrites the interactive one
   */
  /*
  function displayAnalyticsLastUpdated() {
    const lastUpdatedTimestamp = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsLastUpdated) 
      ? parseInt(heirgaprDashboard.analyticsLastUpdated) 
      : null;
    
    const containers = document.querySelectorAll('[data-analytics-last-updated-container]');
    if (containers.length === 0) return;
    
    if (!lastUpdatedTimestamp) {
      containers.forEach(container => {
        container.textContent = 'Last updated: never';
      });
      return;
    }
    
    const now = Math.floor(Date.now() / 1000);
    const secondsAgo = now - lastUpdatedTimestamp;
    
    let timeDisplay;
    if (secondsAgo < 60) {
      timeDisplay = 'just now';
    } else if (secondsAgo < 3600) {
      const minutes = Math.floor(secondsAgo / 60);
      timeDisplay = minutes + ' minute' + (minutes !== 1 ? 's' : '') + ' ago';
    } else if (secondsAgo < 86400) {
      const hours = Math.floor(secondsAgo / 3600);
      timeDisplay = hours + ' hour' + (hours !== 1 ? 's' : '') + ' ago';
    } else {
      const days = Math.floor(secondsAgo / 86400);
      timeDisplay = days + ' day' + (days !== 1 ? 's' : '') + ' ago';
    }
    
    containers.forEach(container => {
      container.textContent = 'Last updated: ' + timeDisplay;
    });
  }
  */

  /**
   * Load all analytics data (images, albums, users)
   * @param {boolean} forceRefresh - If true, bypass cache and regenerate
   */
  function loadAllAnalyticsData(forceRefresh = false) {
    // Prevent analytics access for restricted users
    if (heirgaprDashboard && heirgaprDashboard.isUserRestricted) {
      console.log('Restricted users do not have access to analytics');
      return;
    }
    
    displayAnalyticsLastUpdated(); // Update timestamp display whenever analytics section is accessed
    initializeAnalyticsPageSizeSelects();
    loadAnalyticsData(forceRefresh);
    loadAlbumsData(forceRefresh);
    loadUsersData(forceRefresh);
  }

  /**
   * Initialize analytics select dropdowns to match configured page size
   */
  function initializeAnalyticsPageSizeSelects() {
    const pageSize = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsItemsPerLoad) ? heirgaprDashboard.analyticsItemsPerLoad : 25;
    const selects = [
      document.getElementById('heirgapr-analytics-page-size'),
      document.getElementById('heirgapr-analytics-albums-page-size'),
      document.getElementById('heirgapr-analytics-users-page-size')
    ];
    
    selects.forEach(select => {
      if (select) {
        select.value = pageSize;
      }
    });
  }

  /**
   * Load gallery analytics from server
   * @param {boolean} forceRefresh - If true, bypass cache
   */
  function loadAnalyticsData(forceRefresh = false) {
    const params = {};
    if (forceRefresh) {
      params.force_refresh = 'true';
    }
    
    ajax('heirgapr_get_analytics', params)
      .then(data => {
        if (!data.success || !data.data) {
          const container = document.getElementById('heirgapr-analytics-top-images');
          if (container) {
            container.innerHTML = '<p style="color:#ef4444;text-align:center;padding:20px;">Error loading analytics: ' + (data.error || 'Unknown error') + '</p>';
          }
          return;
        }
        
        const images = data.data.images || [];
        
        displayAnalyticsSummary();
        displayTopPerformingImages(images);
        
        // IMPORTANT: Only update timestamp if we actually forced a refresh
        // This ensures the "time since" only changes when analytics are actually recalculated
        if (forceRefresh) {
          if (typeof heirgaprDashboard !== 'undefined' && data.data.timestamp) {
            heirgaprDashboard.analyticsLastUpdated = data.data.timestamp;
            displayAnalyticsLastUpdated();
          }
        }
      })
      .catch(err => {
        const container = document.getElementById('heirgapr-analytics-top-images');
        if (container) {
          container.innerHTML = '<p style="color:#ef4444;text-align:center;padding:20px;">Error loading analytics: ' + (err?.message || err) + '</p>';
        }
      });
  }

  /**
   * Display summary stats (fetched from pre-calculated option)
   * @param {string} timeframe - The timeframe to display (all_time, this_year, this_month, this_week, today)
   */
  function displayAnalyticsSummary(timeframe = 'all_time') {
    // Fetch pre-calculated summary stats from backend
    ajax('heirgapr_get_analytics_summary', {})
      .then(data => {
        if (!data.success || !data.data || !data.data.summary) {

          return;
        }
        
        const summary = data.data.summary;
        const timeframeSummary = summary[timeframe] || { views: 0, likes: 0, comments: 0, engaged_images: 0 };
        
        const viewsEl = document.getElementById('heirgapr-analytics-total-views');
        const likesEl = document.getElementById('heirgapr-analytics-total-likes');
        const commentsEl = document.getElementById('heirgapr-analytics-total-comments');
        const engagedEl = document.getElementById('heirgapr-analytics-engaged-images');
        
        if (viewsEl) {
          viewsEl.textContent = timeframeSummary.views.toLocaleString();
        }
        if (likesEl) {
          likesEl.textContent = timeframeSummary.likes.toLocaleString();
        }
        if (commentsEl) {
          commentsEl.textContent = timeframeSummary.comments.toLocaleString();
        }
        if (engagedEl) {
          engagedEl.textContent = timeframeSummary.engaged_images;
        }
        
        // Update button styles to show active timeframe
        document.querySelectorAll('.heirgapr-summary-timeframe-btn').forEach(btn => {
          if (btn.getAttribute('data-timeframe') === timeframe) {
            btn.classList.add('active');
          } else {
            btn.classList.remove('active');
          }
        });
      })
      .catch(err => {
        console.error('[DEBUG] Error fetching summary stats:', err);
      });
  }

  /**
   * Display top performing images
   */
  // ========================================
  // ANALYTICS PAGINATION & FILTERING STATE
  // ========================================
  let analyticsState = {
    allImages: [],
    currentPeriod: 'all-time',
    currentTimeframe: 'all_time',
    currentPage: 1,
    pageSize: parseInt((typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsItemsPerLoad) ? heirgaprDashboard.analyticsItemsPerLoad : 25),
    sortBy: 'views',      // Default to 'views' for compatibility with basic analytics. Can sort by 'score', 'likes', 'comments' in advanced mode
    sortDirection: 'desc' // 'asc' or 'desc'
  };

  function displayTopPerformingImages(images) {
    // Store all images for filtering
    analyticsState.allImages = images;
    analyticsState.currentPage = 1;
    
    // Initial render
    renderTopImagesTable();
  }

  function getFilteredImages() {
    const filteredImages = analyticsState.allImages
      .map(img => {
        // Use flat properties from PHP response (not nested in analytics object)
        
        // Use timeframe-specific metrics based on current filter
        let views = img.views || 0;
        let likes = img.likes || 0;
        let comments = img.comments || 0;
        
        if (analyticsState.currentTimeframe === 'today') {
          views = img.views_today || 0;
          likes = img.likes_today || 0;
          comments = img.comments_today || 0;
        } else if (analyticsState.currentTimeframe === 'this_week') {
          views = img.views_this_week || 0;
          likes = img.likes_this_week || 0;
          comments = img.comments_this_week || 0;
        } else if (analyticsState.currentTimeframe === 'this_month') {
          views = img.views_this_month || 0;
          likes = img.likes_this_month || 0;
          comments = img.comments_this_month || 0;
        } else if (analyticsState.currentTimeframe === 'this_year') {
          views = img.views_this_year || 0;
          likes = img.likes_this_year || 0;
          comments = img.comments_this_year || 0;
        }
        
        // Get engagement weights from PHP via heirgaprDashboard
        const weights = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.engagementWeights) 
          ? heirgaprDashboard.engagementWeights
          : { view: 0.1, like: 3, comment: 8 };  // Fallback defaults
        
        // Calculate engagement score using formula: (views * weight_view) + (likes * weight_like) + (comments * weight_comment)
        const metricValue = (views * weights.view) + (likes * weights.like) + (comments * weights.comment);
        
        return {
          ...img,
          views: views,
          likes: likes,
          comments: comments,
          engagementScore: metricValue
        };
      });
    
    // Sort based on current sort state
    filteredImages.sort((a, b) => {
      let aVal, bVal;
      
      switch(analyticsState.sortBy) {
        case 'views':
          aVal = a.views;
          bVal = b.views;
          break;
        case 'likes':
          aVal = a.likes;
          bVal = b.likes;
          break;
        case 'comments':
          aVal = a.comments;
          bVal = b.comments;
          break;
        case 'upload-date':
          aVal = new Date(a.post_date).getTime();
          bVal = new Date(b.post_date).getTime();
          break;
        case 'score':
        default:
          aVal = a.engagementScore;
          bVal = b.engagementScore;
      }
      
      if (analyticsState.sortDirection === 'asc') {
        return aVal - bVal;
      } else {
        return bVal - aVal;
      }
    });
    
    return filteredImages;
  }

  function formatUploadDate(dateStr) {
    if (!dateStr) return 'N/A';
    try {
      const date = new Date(dateStr);
      return date.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
    } catch (e) {
      return 'N/A';
    }
  }

  function renderTopImagesTable() {
    const container = document.getElementById('heirgapr-analytics-top-images');
    if (!container) return;
    
    const filteredImages = getFilteredImages();
    
    // Timeframe buttons (always render)
    const timeframeButtons = `
      <div class="heirgapr-analytics-timeframe-buttons" style="margin-bottom: 16px; display: flex; gap: 8px; flex-wrap: wrap;">
        <button class="heirgapr-timeframe-btn ${analyticsState.currentTimeframe === 'all_time' ? 'active' : ''}" data-timeframe="all_time">All Time</button>
        <button class="heirgapr-timeframe-btn ${analyticsState.currentTimeframe === 'this_year' ? 'active' : ''}" data-timeframe="this_year">This Year</button>
        <button class="heirgapr-timeframe-btn ${analyticsState.currentTimeframe === 'this_month' ? 'active' : ''}" data-timeframe="this_month">This Month</button>
        <button class="heirgapr-timeframe-btn ${analyticsState.currentTimeframe === 'this_week' ? 'active' : ''}" data-timeframe="this_week">This Week</button>
        <button class="heirgapr-timeframe-btn ${analyticsState.currentTimeframe === 'today' ? 'active' : ''}" data-timeframe="today">Today</button>
      </div>
    `;
    
    if (filteredImages.length === 0) {
      container.innerHTML = timeframeButtons + '<p style="color:#999;font-size:14px;text-align:center;padding:20px;">No images with engagement for this period</p>';
      document.getElementById('heirgapr-analytics-pagination').classList.remove('show');
      // Reattach timeframe listeners
      container.querySelectorAll('.heirgapr-timeframe-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
          analyticsState.currentTimeframe = btn.dataset.timeframe;
          analyticsState.currentPage = 1;
          fetchAnalyticsByTimeframe(btn.dataset.timeframe);
        });
      });
      return;
    }
    
    // Calculate pagination
    const totalPages = Math.ceil(filteredImages.length / analyticsState.pageSize);
    const startIdx = (analyticsState.currentPage - 1) * analyticsState.pageSize;
    const endIdx = startIdx + analyticsState.pageSize;
    const pageImages = filteredImages.slice(startIdx, endIdx);
    
    
    // Render table
    const isEngagementAddonActive = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isEngagementAddonActive);
    let tableHTML = `
      <table class="heirgapr-analytics-table">
        <thead>
          <tr>
            <th>Image</th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-header" data-sort="upload-date">Upload Date <span class="heirgapr-sort-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-header" data-sort="views">Views <span class="heirgapr-sort-indicator"></span></button></th>
            ${isEngagementAddonActive ? `
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-header" data-sort="likes">Likes <span class="heirgapr-sort-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-header" data-sort="comments">Comments <span class="heirgapr-sort-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-header" data-sort="score">Score <span class="heirgapr-sort-indicator"></span></button> <span class="heirgapr-tooltip-icon" title="Engagement Score = (Views × 0.1) + (Likes × 3) + (Comments × 8)">?</span></th>
            ` : ''}
          </tr>
        </thead>
        <tbody>
    `;
    
    pageImages.forEach((img, idx) => {
      const globalIdx = startIdx + idx + 1;
      const uploadDate = formatUploadDate(img.post_date);
      
      tableHTML += `
        <tr>
          <td>
            <div class="heirgapr-analytics-table-image">
              <span class="heirgapr-analytics-rank-number">${globalIdx}.</span>
              <img src="${img.thumb_url}" alt="${img.title}" class="heirgapr-analytics-table-thumbnail" style="cursor:pointer;" onerror="this.style.display='none';" onclick="window.viewEnlargedAvatar('${img.thumb_url}', '${img.title.replace(/'/g, "\\'")}', true)" title="Click to enlarge" />
            </div>
          </td>
          <td style="text-align: center;"><small>${uploadDate}</small></td>
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${img.views.toLocaleString()}</span></td>
          ${isEngagementAddonActive ? `
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${img.likes.toLocaleString()}</span></td>
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${img.comments.toLocaleString()}</span></td>
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${img.engagementScore?.toFixed(0) || '0'}</span></td>
          ` : ''}
        </tr>
      `;
    });
    
    tableHTML += `
        </tbody>
      </table>
    `;
    
    container.innerHTML = timeframeButtons + tableHTML;
    
    // Set up timeframe button listeners
    container.querySelectorAll('.heirgapr-timeframe-btn').forEach(btn => {
      btn.addEventListener('click', (e) => {
        const timeframe = e.target.dataset.timeframe;
        analyticsState.currentTimeframe = timeframe;
        analyticsState.currentPage = 1;
        fetchAnalyticsByTimeframe(timeframe);
      });
    });
    
    // Set up sort header listeners
    setupSortHeaders();
    
    // Update pagination UI
    updatePaginationUI(totalPages);
  }

  function setupSortHeaders() {
    const sortHeaders = document.querySelectorAll('.heirgapr-analytics-sort-header');
    sortHeaders.forEach(btn => {
      btn.addEventListener('click', function() {
        const sortColumn = this.dataset.sort;
        
        // If clicking same column, toggle direction; otherwise set new column and reset to desc
        if (analyticsState.sortBy === sortColumn) {
          analyticsState.sortDirection = analyticsState.sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
          analyticsState.sortBy = sortColumn;
          analyticsState.sortDirection = 'desc';
        }
        
        // Reset to page 1 and re-render
        analyticsState.currentPage = 1;
        renderTopImagesTable();
      });
    });
    
    // Update sort indicators
    updateSortIndicators();
  }

  function updateSortIndicators() {
    const sortHeaders = document.querySelectorAll('.heirgapr-analytics-sort-header');
    sortHeaders.forEach(btn => {
      const indicator = btn.querySelector('.heirgapr-sort-indicator');
      if (btn.dataset.sort === analyticsState.sortBy) {
        indicator.textContent = analyticsState.sortDirection === 'asc' ? '▲' : '▼';
        btn.style.color = '#667eea';
        btn.style.fontWeight = '600';
      } else {
        indicator.textContent = '';
        btn.style.color = 'inherit';
        btn.style.fontWeight = 'inherit';
      }
    });
  }

  function updatePaginationUI(totalPages) {
    const paginationDiv = document.getElementById('heirgapr-analytics-pagination');
    if (!paginationDiv) return;
    
    const prevBtn = document.getElementById('heirgapr-analytics-prev-page');
    const nextBtn = document.getElementById('heirgapr-analytics-next-page');
    const pageInfo = document.getElementById('heirgapr-analytics-page-info');
    const pageSizeSelect = document.getElementById('heirgapr-analytics-page-size');
    
    // Always show pagination for testing/page size selection
    paginationDiv.classList.add('show');
    
    // Update button states
    prevBtn.disabled = analyticsState.currentPage === 1;
    nextBtn.disabled = analyticsState.currentPage === totalPages;
    
    // Hide prev/next buttons if only 1 page, but keep page info and size selector visible
    if (totalPages <= 1) {
      prevBtn.style.display = 'none';
      nextBtn.style.display = 'none';
      pageInfo.textContent = `${analyticsState.pageSize} per page`;
    } else {
      prevBtn.style.display = 'inline-block';
      nextBtn.style.display = 'inline-block';
      pageInfo.textContent = `Page ${analyticsState.currentPage} of ${totalPages}`;
    }
    
    // Remove old listeners and add new ones
    const newPrevBtn = prevBtn.cloneNode(true);
    const newNextBtn = nextBtn.cloneNode(true);
    prevBtn.replaceWith(newPrevBtn);
    nextBtn.replaceWith(newNextBtn);
    
    newPrevBtn.addEventListener('click', () => {
      if (analyticsState.currentPage > 1) {
        analyticsState.currentPage--;
        renderTopImagesTable();
        setTimeout(() => {
          document.getElementById('heirgapr-analytics-images-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    });
    
    newNextBtn.addEventListener('click', () => {
      if (analyticsState.currentPage < totalPages) {
        analyticsState.currentPage++;
        renderTopImagesTable();
        setTimeout(() => {
          document.getElementById('heirgapr-analytics-images-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    });
    
    // Page size change
    pageSizeSelect.removeEventListener('change', handlePageSizeChange);
    pageSizeSelect.addEventListener('change', handlePageSizeChange);
  }

  function handlePageSizeChange(e) {
    analyticsState.pageSize = parseInt(e.target.value);
    analyticsState.currentPage = 1;
    renderTopImagesTable();
    // Scroll to the heading
    document.getElementById('heirgapr-analytics-images-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  /**
   * Shared function to refresh analytics data
   */




  // ========================================
  // ALBUM ANALYTICS
  // ========================================
  let albumsAnalyticsState = {
    allAlbums: [],
    currentTimeframe: 'all_time',
    currentPage: 1,
    pageSize: parseInt((typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsItemsPerLoad) ? heirgaprDashboard.analyticsItemsPerLoad : 25),
    sortBy: 'views',
    sortDirection: 'desc'
  };

  function loadAlbumsData(forceRefresh = false) {
    // Fetch all-time albums with engagement data (now queries wp_heirloom_album_analytics)
    ajax('heirgapr_get_albums_by_timeframe', { timeframe: 'all_time', force_refresh: forceRefresh })
      .then(data => {

        if (!data.success || !data.data) {

          return;
        }
        
        const albums = data.data.albums || [];

        albums.forEach(album => {

        });
        
        displayTopPerformingAlbums(albums);
      })
      .catch(err => {
        console.error('[DEBUG] AJAX error:', err);
      });
  }

  function displayTopPerformingAlbums(albums) {
    albumsAnalyticsState.allAlbums = albums;
    albumsAnalyticsState.currentPage = 1;
    renderTopAlbumsTable();
  }

  function getFilteredAlbums() {
    return albumsAnalyticsState.allAlbums
      .map((album, idx) => {
        // Use flat properties from PHP response (not nested in analytics object)
        
        // Use timeframe-specific metrics based on current filter
        let views = album.views || 0;
        let likes = album.likes || 0;
        let comments = album.comments || 0;
        
        if (albumsAnalyticsState.currentTimeframe === 'today') {
          views = album.views_today || 0;
          likes = album.likes_today || 0;
          comments = album.comments_today || 0;
        } else if (albumsAnalyticsState.currentTimeframe === 'this_week') {
          views = album.views_this_week || 0;
          likes = album.likes_this_week || 0;
          comments = album.comments_this_week || 0;
        } else if (albumsAnalyticsState.currentTimeframe === 'this_month') {
          views = album.views_this_month || 0;
          likes = album.likes_this_month || 0;
          comments = album.comments_this_month || 0;
        } else if (albumsAnalyticsState.currentTimeframe === 'this_year') {
          views = album.views_this_year || 0;
          likes = album.likes_this_year || 0;
          comments = album.comments_this_year || 0;
        }
        
        const weights = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.engagementWeights) 
          ? heirgaprDashboard.engagementWeights
          : { view: 0.1, like: 3, comment: 8 };
        
        const engagementScore = (views * weights.view) + (likes * weights.like) + (comments * weights.comment);
        
        return {
          ...album,
          views: views,
          likes: likes,
          comments: comments,
          engagementScore: engagementScore
        };
      })
      .sort((a, b) => {
        let aVal, bVal;
        switch(albumsAnalyticsState.sortBy) {
          case 'views':
            aVal = a.views;
            bVal = b.views;
            break;
          case 'likes':
            aVal = a.likes;
            bVal = b.likes;
            break;
          case 'comments':
            aVal = a.comments;
            bVal = b.comments;
            break;
          case 'score':
          default:
            aVal = a.engagementScore;
            bVal = b.engagementScore;
        }
        return albumsAnalyticsState.sortDirection === 'asc' ? aVal - bVal : bVal - aVal;
      });
  }

  function renderTopAlbumsTable() {
    const container = document.getElementById('heirgapr-analytics-top-albums');
    if (!container) return;
    
    const filteredAlbums = getFilteredAlbums();

    // Timeframe buttons (always render)
    const timeframeButtons = `
      <div class="heirgapr-analytics-timeframe-buttons" style="margin-bottom: 16px; display: flex; gap: 8px; flex-wrap: wrap;">
        <button class="heirgapr-timeframe-btn ${albumsAnalyticsState.currentTimeframe === 'all_time' ? 'active' : ''}" data-timeframe="all_time" data-type="albums">All Time</button>
        <button class="heirgapr-timeframe-btn ${albumsAnalyticsState.currentTimeframe === 'this_year' ? 'active' : ''}" data-timeframe="this_year" data-type="albums">This Year</button>
        <button class="heirgapr-timeframe-btn ${albumsAnalyticsState.currentTimeframe === 'this_month' ? 'active' : ''}" data-timeframe="this_month" data-type="albums">This Month</button>
        <button class="heirgapr-timeframe-btn ${albumsAnalyticsState.currentTimeframe === 'this_week' ? 'active' : ''}" data-timeframe="this_week" data-type="albums">This Week</button>
        <button class="heirgapr-timeframe-btn ${albumsAnalyticsState.currentTimeframe === 'today' ? 'active' : ''}" data-timeframe="today" data-type="albums">Today</button>
      </div>
    `;
    
    if (filteredAlbums.length === 0) {
      container.innerHTML = timeframeButtons + '<p style="color:#999;font-size:14px;text-align:center;padding:20px;">No albums with engagement for this period</p>';
      document.getElementById('heirgapr-analytics-albums-pagination').classList.remove('show');
      // Reattach timeframe listeners
      container.querySelectorAll('.heirgapr-timeframe-btn[data-type="albums"]').forEach(btn => {
        btn.addEventListener('click', (e) => {
          albumsAnalyticsState.currentTimeframe = btn.dataset.timeframe;
          albumsAnalyticsState.currentPage = 1;
          fetchAlbumsByTimeframe(btn.dataset.timeframe);
        });
      });
      return;
    }
    
    const totalPages = Math.ceil(filteredAlbums.length / albumsAnalyticsState.pageSize);
    const startIdx = (albumsAnalyticsState.currentPage - 1) * albumsAnalyticsState.pageSize;
    const endIdx = startIdx + albumsAnalyticsState.pageSize;
    const pageAlbums = filteredAlbums.slice(startIdx, endIdx);
    
    const isEngagementAddonActive = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isEngagementAddonActive);
    let tableHTML = `
      <table class="heirgapr-analytics-table">
        <thead>
          <tr>
            <th>Album</th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-albums-header" data-sort="views">Views <span class="heirgapr-sort-albums-indicator"></span></button></th>
            ${isEngagementAddonActive ? `
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-albums-header" data-sort="likes">Likes <span class="heirgapr-sort-albums-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-albums-header" data-sort="comments">Comments <span class="heirgapr-sort-albums-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-albums-header" data-sort="score">Score <span class="heirgapr-sort-albums-indicator"></span></button> <span class="heirgapr-tooltip-icon" title="Engagement Score = (Views × 0.1) + (Likes × 3) + (Comments × 8)">?</span></th>
            ` : ''}
          </tr>
        </thead>
        <tbody>
    `;
    
    pageAlbums.forEach((album, idx) => {
      const globalIdx = startIdx + idx + 1;
      tableHTML += `
        <tr>
          <td>
            <div class="heirgapr-analytics-table-image">
              <span id="heirgapr-analytics-rank-${idx}" class="heirgapr-analytics-rank-number">${globalIdx}.</span>
              <span id="heirgapr-analytics-album-name-${idx}" class="heirgapr-analytics-album-name">${album.name}</span>
              <span id="heirgapr-analytics-image-count-${idx}" class="heirgapr-analytics-image-count">(${album.count} images)</span>
            </div>
          </td>
          <td class="heirgapr-analytics-metric-cell"><span class="heirgapr-analytics-metric-number">${album.views.toLocaleString()}</span></td>
          ${isEngagementAddonActive ? `
          <td class="heirgapr-analytics-metric-cell"><span class="heirgapr-analytics-metric-number">${album.likes.toLocaleString()}</span></td>
          <td class="heirgapr-analytics-metric-cell"><span class="heirgapr-analytics-metric-number">${album.comments.toLocaleString()}</span></td>
          <td class="heirgapr-analytics-metric-cell"><span class="heirgapr-analytics-metric-number">${album.engagementScore?.toFixed(0) || '0'}</span></td>
          ` : ''}
        </tr>
      `;
    });
    
    tableHTML += `</tbody></table>`;
    container.innerHTML = timeframeButtons + tableHTML;
    
    // Set up timeframe button listeners
    container.querySelectorAll('.heirgapr-timeframe-btn[data-type="albums"]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        const timeframe = e.target.dataset.timeframe;
        albumsAnalyticsState.currentTimeframe = timeframe;
        albumsAnalyticsState.currentPage = 1;
        fetchAlbumsByTimeframe(timeframe);
      });
    });
    
    setupSortHeadersAlbums();
    updatePaginationUIAlbums(totalPages);
  }

  function setupSortHeadersAlbums() {
    const sortHeaders = document.querySelectorAll('.heirgapr-analytics-sort-albums-header');
    sortHeaders.forEach(btn => {
      btn.addEventListener('click', function() {
        const sortColumn = this.dataset.sort;
        if (albumsAnalyticsState.sortBy === sortColumn) {
          albumsAnalyticsState.sortDirection = albumsAnalyticsState.sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
          albumsAnalyticsState.sortBy = sortColumn;
          albumsAnalyticsState.sortDirection = 'desc';
        }
        albumsAnalyticsState.currentPage = 1;
        renderTopAlbumsTable();
      });
    });
    
    const sortHeaders2 = document.querySelectorAll('.heirgapr-analytics-sort-albums-header');
    sortHeaders2.forEach(btn => {
      const indicator = btn.querySelector('.heirgapr-sort-albums-indicator');
      if (btn.dataset.sort === albumsAnalyticsState.sortBy) {
        indicator.textContent = albumsAnalyticsState.sortDirection === 'asc' ? '▲' : '▼';
        btn.style.color = '#667eea';
        btn.style.fontWeight = '600';
      } else {
        indicator.textContent = '';
        btn.style.color = 'inherit';
        btn.style.fontWeight = 'inherit';
      }
    });
  }

  function updatePaginationUIAlbums(totalPages) {
    const paginationDiv = document.getElementById('heirgapr-analytics-albums-pagination');
    if (!paginationDiv) return;
    
    const prevBtn = document.getElementById('heirgapr-analytics-albums-prev-page');
    const nextBtn = document.getElementById('heirgapr-analytics-albums-next-page');
    const pageInfo = document.getElementById('heirgapr-analytics-albums-page-info');
    const pageSizeSelect = document.getElementById('heirgapr-analytics-albums-page-size');
    
    paginationDiv.classList.add('show');
    prevBtn.disabled = albumsAnalyticsState.currentPage === 1;
    nextBtn.disabled = albumsAnalyticsState.currentPage === totalPages;
    
    if (totalPages <= 1) {
      prevBtn.style.display = 'none';
      nextBtn.style.display = 'none';
      pageInfo.textContent = `${albumsAnalyticsState.pageSize} per page`;
    } else {
      prevBtn.style.display = 'inline-block';
      nextBtn.style.display = 'inline-block';
      pageInfo.textContent = `Page ${albumsAnalyticsState.currentPage} of ${totalPages}`;
    }
    
    const newPrevBtn = prevBtn.cloneNode(true);
    const newNextBtn = nextBtn.cloneNode(true);
    prevBtn.replaceWith(newPrevBtn);
    nextBtn.replaceWith(newNextBtn);
    
    newPrevBtn.addEventListener('click', () => {
      if (albumsAnalyticsState.currentPage > 1) {
        albumsAnalyticsState.currentPage--;
        renderTopAlbumsTable();
        setTimeout(() => {
          document.getElementById('heirgapr-analytics-albums-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    });
    
    newNextBtn.addEventListener('click', () => {
      if (albumsAnalyticsState.currentPage < totalPages) {
        albumsAnalyticsState.currentPage++;
        renderTopAlbumsTable();
        setTimeout(() => {
          document.getElementById('heirgapr-analytics-albums-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    });
    
    pageSizeSelect.removeEventListener('change', handlePageSizeChangeAlbums);
    pageSizeSelect.addEventListener('change', handlePageSizeChangeAlbums);
  }

  function handlePageSizeChangeAlbums(e) {
    albumsAnalyticsState.pageSize = parseInt(e.target.value);
    albumsAnalyticsState.currentPage = 1;
    renderTopAlbumsTable();
    // Scroll to the heading
    document.getElementById('heirgapr-analytics-albums-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  // ========================================
  // USER ANALYTICS
  // ========================================
  let usersAnalyticsState = {
    allUsers: [],
    currentTimeframe: 'all_time',
    currentPage: 1,
    pageSize: parseInt((typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.analyticsItemsPerLoad) ? heirgaprDashboard.analyticsItemsPerLoad : 25),
    sortBy: 'views',
    sortDirection: 'desc'
  };

  function loadUsersData(forceRefresh = false) {
    // Fetch all-time users with engagement data (queries wp_heirloom_user_analytics)
    ajax('heirgapr_get_users_by_timeframe', { timeframe: 'all_time', force_refresh: forceRefresh })
      .then(data => {
        if (!data.success || !data.data) return;
        const users = data.data.users || [];
        displayTopContributingUsers(users);
      })
      .catch(err => {});
  }

  function displayTopContributingUsers(users) {
    usersAnalyticsState.allUsers = users;
    usersAnalyticsState.currentPage = 1;
    renderTopUsersTable();
  }

  function getFilteredUsers() {
    return usersAnalyticsState.allUsers
      .map(user => {
        // Use flat properties from PHP response (not nested in analytics object)
        
        // Use timeframe-specific metrics based on current filter
        let views = user.views || 0;
        let likes = user.likes || 0;
        let comments = user.comments || 0;
        
        if (usersAnalyticsState.currentTimeframe === 'today') {
          views = user.views_today || 0;
          likes = user.likes_today || 0;
          comments = user.comments_today || 0;
        } else if (usersAnalyticsState.currentTimeframe === 'this_week') {
          views = user.views_this_week || 0;
          likes = user.likes_this_week || 0;
          comments = user.comments_this_week || 0;
        } else if (usersAnalyticsState.currentTimeframe === 'this_month') {
          views = user.views_this_month || 0;
          likes = user.likes_this_month || 0;
          comments = user.comments_this_month || 0;
        } else if (usersAnalyticsState.currentTimeframe === 'this_year') {
          views = user.views_this_year || 0;
          likes = user.likes_this_year || 0;
          comments = user.comments_this_year || 0;
        }
        
        const weights = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.engagementWeights) 
          ? heirgaprDashboard.engagementWeights
          : { view: 0.1, like: 3, comment: 8 };
        
        const engagementScore = (views * weights.view) + (likes * weights.like) + (comments * weights.comment);
        
        return {
          ...user,
          views: views,
          likes: likes,
          comments: comments,
          engagementScore: engagementScore
        };
      })
      .sort((a, b) => {
        let aVal, bVal;
        switch(usersAnalyticsState.sortBy) {
          case 'views':
            aVal = a.views;
            bVal = b.views;
            break;
          case 'likes':
            aVal = a.likes;
            bVal = b.likes;
            break;
          case 'comments':
            aVal = a.comments;
            bVal = b.comments;
            break;
          case 'score':
          default:
            aVal = a.engagementScore;
            bVal = b.engagementScore;
        }
        return usersAnalyticsState.sortDirection === 'asc' ? aVal - bVal : bVal - aVal;
      });
  }

  function renderTopUsersTable() {
    const container = document.getElementById('heirgapr-analytics-top-users');
    if (!container) return;
    
    const filteredUsers = getFilteredUsers();
    
    // Always render timeframe buttons first
    const timeframeButtons = `
      <div class="heirgapr-analytics-timeframe-buttons" style="margin-bottom: 16px; display: flex; gap: 8px; flex-wrap: wrap;">
        <button class="heirgapr-timeframe-btn ${usersAnalyticsState.currentTimeframe === 'all_time' ? 'active' : ''}" data-timeframe="all_time" data-type="users">All Time</button>
        <button class="heirgapr-timeframe-btn ${usersAnalyticsState.currentTimeframe === 'this_year' ? 'active' : ''}" data-timeframe="this_year" data-type="users">This Year</button>
        <button class="heirgapr-timeframe-btn ${usersAnalyticsState.currentTimeframe === 'this_month' ? 'active' : ''}" data-timeframe="this_month" data-type="users">This Month</button>
        <button class="heirgapr-timeframe-btn ${usersAnalyticsState.currentTimeframe === 'this_week' ? 'active' : ''}" data-timeframe="this_week" data-type="users">This Week</button>
        <button class="heirgapr-timeframe-btn ${usersAnalyticsState.currentTimeframe === 'today' ? 'active' : ''}" data-timeframe="today" data-type="users">Today</button>
      </div>
    `;
    
    if (filteredUsers.length === 0) {
      container.innerHTML = timeframeButtons + '<p style="color:#999;font-size:14px;text-align:center;padding:20px;">No user engagement for this period</p>';
      document.getElementById('heirgapr-analytics-users-pagination').classList.remove('show');
      // Reattach timeframe listeners even when no data
      container.querySelectorAll('.heirgapr-timeframe-btn[data-type="users"]').forEach(btn => {
        btn.addEventListener('click', (e) => {
          usersAnalyticsState.currentTimeframe = btn.dataset.timeframe;
          usersAnalyticsState.currentPage = 1;
          fetchUsersByTimeframe(btn.dataset.timeframe);
        });
      });
      return;
    }
    
    const totalPages = Math.ceil(filteredUsers.length / usersAnalyticsState.pageSize);
    const startIdx = (usersAnalyticsState.currentPage - 1) * usersAnalyticsState.pageSize;
    const endIdx = startIdx + usersAnalyticsState.pageSize;
    const pageUsers = filteredUsers.slice(startIdx, endIdx);
    
    
    const isEngagementAddonActive = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isEngagementAddonActive);
    let tableHTML = `
      <table class="heirgapr-analytics-table">
        <thead>
          <tr>
            <th>User</th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-users-header" data-sort="views">Views <span class="heirgapr-sort-users-indicator"></span></button></th>
            ${isEngagementAddonActive ? `
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-users-header" data-sort="likes">Likes <span class="heirgapr-sort-users-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-users-header" data-sort="comments">Comments <span class="heirgapr-sort-users-indicator"></span></button></th>
            <th style="text-align: center;"><button class="heirgapr-analytics-sort-users-header" data-sort="score">Score <span class="heirgapr-sort-users-indicator"></span></button> <span class="heirgapr-tooltip-icon" title="Engagement Score = (Views × 0.1) + (Likes × 3) + (Comments × 8)">?</span></th>
            ` : ''}
          </tr>
        </thead>
        <tbody>
    `;
    
    pageUsers.forEach((user, idx) => {
      const globalIdx = startIdx + idx + 1;
      
      tableHTML += `
        <tr>
          <td>
            <div class="heirgapr-analytics-table-image">
              <span class="heirgapr-analytics-rank-number">${globalIdx}.</span>
              <span style="font-weight: 500; margin-left: 8px;">${escapeHtml(formatUserDisplayName(user))}</span>
            </div>
          </td>
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${user.views.toLocaleString()}</span></td>
          ${isEngagementAddonActive ? `
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${user.likes.toLocaleString()}</span></td>
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${user.comments.toLocaleString()}</span></td>
          <td style="text-align: center;"><span class="heirgapr-analytics-metric-number">${user.engagementScore?.toFixed(0) || '0'}</span></td>
          ` : ''}
        </tr>
      `;
    });
    
    tableHTML += `</tbody></table>`;
    container.innerHTML = timeframeButtons + tableHTML;
    
    // Set up timeframe button listeners
    container.querySelectorAll('.heirgapr-timeframe-btn[data-type="users"]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        const timeframe = e.target.dataset.timeframe;
        usersAnalyticsState.currentTimeframe = timeframe;
        usersAnalyticsState.currentPage = 1;
        fetchUsersByTimeframe(timeframe);
      });
    });
    
    setupSortHeadersUsers();
    updatePaginationUIUsers(totalPages);
  }

  function setupSortHeadersUsers() {
    const sortHeaders = document.querySelectorAll('.heirgapr-analytics-sort-users-header');
    sortHeaders.forEach(btn => {
      btn.addEventListener('click', function() {
        const sortColumn = this.dataset.sort;
        if (usersAnalyticsState.sortBy === sortColumn) {
          usersAnalyticsState.sortDirection = usersAnalyticsState.sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
          usersAnalyticsState.sortBy = sortColumn;
          usersAnalyticsState.sortDirection = 'desc';
        }
        usersAnalyticsState.currentPage = 1;
        renderTopUsersTable();
      });
    });
    
    const sortHeaders2 = document.querySelectorAll('.heirgapr-analytics-sort-users-header');
    sortHeaders2.forEach(btn => {
      const indicator = btn.querySelector('.heirgapr-sort-users-indicator');
      if (btn.dataset.sort === usersAnalyticsState.sortBy) {
        indicator.textContent = usersAnalyticsState.sortDirection === 'asc' ? '▲' : '▼';
        btn.style.color = '#667eea';
        btn.style.fontWeight = '600';
      } else {
        indicator.textContent = '';
        btn.style.color = 'inherit';
        btn.style.fontWeight = 'inherit';
      }
    });
  }

  function updatePaginationUIUsers(totalPages) {
    const paginationDiv = document.getElementById('heirgapr-analytics-users-pagination');
    if (!paginationDiv) return;
    
    const prevBtn = document.getElementById('heirgapr-analytics-users-prev-page');
    const nextBtn = document.getElementById('heirgapr-analytics-users-next-page');
    const pageInfo = document.getElementById('heirgapr-analytics-users-page-info');
    const pageSizeSelect = document.getElementById('heirgapr-analytics-users-page-size');
    
    paginationDiv.classList.add('show');
    prevBtn.disabled = usersAnalyticsState.currentPage === 1;
    nextBtn.disabled = usersAnalyticsState.currentPage === totalPages;
    
    if (totalPages <= 1) {
      prevBtn.style.display = 'none';
      nextBtn.style.display = 'none';
      pageInfo.textContent = `${usersAnalyticsState.pageSize} per page`;
    } else {
      prevBtn.style.display = 'inline-block';
      nextBtn.style.display = 'inline-block';
      pageInfo.textContent = `Page ${usersAnalyticsState.currentPage} of ${totalPages}`;
    }
    
    const newPrevBtn = prevBtn.cloneNode(true);
    const newNextBtn = nextBtn.cloneNode(true);
    prevBtn.replaceWith(newPrevBtn);
    nextBtn.replaceWith(newNextBtn);
    
    newPrevBtn.addEventListener('click', () => {
      if (usersAnalyticsState.currentPage > 1) {
        usersAnalyticsState.currentPage--;
        renderTopUsersTable();
        setTimeout(() => {
          document.getElementById('heirgapr-analytics-users-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    });
    
    newNextBtn.addEventListener('click', () => {
      if (usersAnalyticsState.currentPage < totalPages) {
        usersAnalyticsState.currentPage++;
        renderTopUsersTable();
        setTimeout(() => {
          document.getElementById('heirgapr-analytics-users-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }, 50);
      }
    });
    
    pageSizeSelect.removeEventListener('change', handlePageSizeChangeUsers);
    pageSizeSelect.addEventListener('change', handlePageSizeChangeUsers);
  }

  function handlePageSizeChangeUsers(e) {
    usersAnalyticsState.pageSize = parseInt(e.target.value);
    usersAnalyticsState.currentPage = 1;
    renderTopUsersTable();
    // Scroll to the heading
    document.getElementById('heirgapr-analytics-users-heading').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  /**
   * Fetch image analytics filtered by timeframe
   */
  /**
   * Fetch image analytics filtered by timeframe
   */
  function fetchAnalyticsByTimeframe(timeframe) {
    // Update state and re-render with existing cached data
    // No need to call server - all timeframe data is already in the analytics object
    analyticsState.currentTimeframe = timeframe;
    analyticsState.currentPage = 1;
    renderTopImagesTable();
  }

  /**
   * Fetch album analytics filtered by timeframe
   */
  /**
   * Fetch album analytics filtered by timeframe
   */
  function fetchAlbumsByTimeframe(timeframe) {
    // Update state and re-render with existing cached data
    // No need to call server - all timeframe data is already in the analytics object
    albumsAnalyticsState.currentTimeframe = timeframe;
    albumsAnalyticsState.currentPage = 1;
    renderTopAlbumsTable();
  }

  /**
   * Fetch user analytics filtered by timeframe
   */
  function fetchUsersByTimeframe(timeframe) {
    // Update state and re-render with existing cached data
    // No need to call server - all timeframe data is already in the analytics object
    usersAnalyticsState.currentTimeframe = timeframe;
    usersAnalyticsState.currentPage = 1;
    renderTopUsersTable();
  }

  /**
   * Refresh analytics data from server
   * Called when user clicks the refresh icon
   */
  function refreshAnalyticsData(onComplete) {
    // First, refresh all analytics tables (images, albums, users) with time-windowed metrics
    ajax('heirgapr_refresh_all_analytics', { force_refresh: true })
      .then(data => {

        
        // Reset all timeframe states to "All Time"
        albumsAnalyticsState.currentTimeframe = 'all_time';
        albumsAnalyticsState.currentPage = 1;
        usersAnalyticsState.currentTimeframe = 'all_time';
        usersAnalyticsState.currentPage = 1;
        analyticsState.currentTimeframe = 'all_time';
        analyticsState.currentPage = 1;
        
        // Update all timeframe buttons to show "All Time" as active
        document.querySelectorAll('.heirgapr-timeframe-btn').forEach(btn => {
          if (btn.dataset.timeframe === 'all_time') {
            btn.classList.add('active');
          } else {
            btn.classList.remove('active');
          }
        });
        
        // Now load the fresh data
        loadAllAnalyticsData(true); // Pass true to force refresh and bypass cache
        
        // Call completion callback if provided
        if (typeof onComplete === 'function') {
          onComplete();
        }
      })
      .catch(err => {
        console.error('[Analytics] Refresh failed:', err);
        // Still try to load data even if refresh fails
        loadAllAnalyticsData(true);
        
        // Call completion callback if provided (even on error)
        if (typeof onComplete === 'function') {
          onComplete();
        }
      });
  }

  // ========================================
  // INITIALIZATION - Wait for gallery.js
  // ========================================
  
  function waitForDependencies() {
    if (typeof ajax === 'undefined' || typeof heirgaprDashboard === 'undefined') {
      setTimeout(waitForDependencies, 50);
      return;
    }
    initializeDashboard();
  }

  function initializeDashboard() {
    initializeUserManagement();
    initializeSettings();
    initializeCollections();
    initializeAlbumsPeople();
    
    // Load standard fields (core functionality - always needed)
    loadStandardFields();
    
    // Trigger hook for add-ons to initialize (e.g., custom fields add-on)
    if (window.heirgapr && window.heirgapr.hooks) {
      window.heirgapr.hooks.doAction('HEIRGAPR_Dashboard_ready');
    }
    
    initializeAnalytics();
    // Pro feature gating now handled directly in pauseAllShares, unpauseAllShares, removeAllShares
  }

  // ========================================
  // CONSTANTS
  // ========================================
  
  const MAX_NAME_LENGTH = 32; // Max characters for album names and person display names

  // ========================================
  // USER MANAGEMENT (Admins Only)
  // ========================================
  
  // SECURITY: AJAX URL must be localized via wp_localize_script() in PHP
  const ajaxUrl = (typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.ajaxUrl) ? heirgaprDashboard.ajaxUrl : null;
  
  /**
   * Initialize user management UI and event handlers
   */
  function initializeUserManagement() {
    if (!ajaxUrl) {
      console.error('User management: AJAX URL not configured via wp_localize_script');
      return;
    }
    
    const usersContainer = document.getElementById('heirgapr-users-container');
    const addUserBtn = document.getElementById('heirgapr-add-user-btn');
    const accessRequestsContainer = document.getElementById('heirgapr-access-requests-container');
    
    // Only run if elements exist (i.e., user is admin)
    if (!usersContainer || !addUserBtn) return;
    
    let usersData = null;
    let listenersAttached = false;
    
    /**
     * Fetch and render users list from server
     */
    function loadUsers() {
      ajax('heirgapr_get_users', {})
      .then(data => {
        // Check for auth/permission errors first
        if (typeof window.handleAjaxError === 'function' && handleAjaxError(data)) {
          usersContainer.innerHTML = '';
          return;
        }
        
        if (data.success) {
          usersData = data.data;
          // Wait for heirgaprDashboard to be available before rendering
          if (typeof window.heirgaprDashboard !== 'undefined') {
            renderUsers();
          } else {
            setTimeout(() => {
              if (typeof window.heirgaprDashboard !== 'undefined') {
                renderUsers();
              } else {
                setTimeout(renderUsers, 500);
              }
            }, 100);
          }
        } else {
          usersContainer.innerHTML = '<p style="color:#ef4444;">' + (data.data?.message || 'Failed to load users') + '</p>';
        }
      })
      .catch(err => {
        let message = 'Network error loading users';
        if (err?._status === 401) message = 'Session expired. Please log in again.';
        else if (err?._status === 403) message = 'You do not have permission to view users.';
        else if (err?._status >= 500) message = 'Server error loading users. Please try again.';
        usersContainer.innerHTML = '<p style="color:#ef4444;">' + message + '</p>';
      });
    }
    
    // Expose loadUsers globally so it can be called from other contexts (e.g., gallery.js)
    window.loadUsers = loadUsers;
    
    // Load users on page load
    loadUsers();
    if (accessRequestsContainer) loadAccessRequests();
    
    // Expose globally so modal approval handler can call it
    window.heirgaprLoadUsersData = loadUsers;
    
    addUserBtn.addEventListener('click', () => {
      showAddUserModal();
    });
    
    /**
     * Render users summary cards and table
     */
    function renderUsers() {
      if (!usersData) return;
      
      const { users, counts, limits } = usersData;
      
      let html = '<div class="heirgapr-users-summary"><div class="heirgapr-users-grid">';
      
      // Summary cards for each role
      ['admin', 'manager', 'standard'].forEach(role => {
        const classMap = { standard: 'standard' };
        const cardClass = classMap[role] || role;
        html += `
          <div class="heirgapr-user-card ${cardClass}">
            <div class="heirgapr-user-card-count">${counts[role] || 0}</div>
            <div class="heirgapr-user-card-label">${heirgaprDashboard.roleDisplayNames[role]} ${(counts[role] || 0) === 1 ? 'User' : 'Users'}</div>
            <div class="heirgapr-user-card-description">${heirgaprDashboard.roleDescriptions[role]}</div>
          </div>
        `;
      });
      
      html += '</div></div>';
      
      // Users table
      html += '<div class="heirgapr-users-list-section"><h3 class="heirgapr-users-list-title">All Users</h3>';
      
      if (users.length === 0) {
        html += '<p class="heirgapr-users-empty">No users yet. Click "Add User" to get started.</p>';
      } else {
        html += '<div class="heirgapr-users-table-wrapper"><table class="heirgapr-users-table"><thead><tr>';
        html += '<th>User</th><th>Email</th><th class="heirgapr-text-center"></th><th class="heirgapr-text-center">Role</th><th class="heirgapr-text-center"></th>';
        html += '</tr></thead><tbody>';
        
        // Sort: current user first, then by role (admin → manager → standard), then by name
        const currentUserId = (typeof window.heirgaprDashboard !== 'undefined' && window.heirgaprDashboard.currentUserId) ? parseInt(window.heirgaprDashboard.currentUserId) : 0;
        const roleOrder = { 'admin': 0, 'manager': 1, 'standard': 2 };
        
        const sortedUsers = users.sort((a, b) => {
          // Current user always first
          const aIsCurrent = parseInt(a.id) === currentUserId ? 1 : 0;
          const bIsCurrent = parseInt(b.id) === currentUserId ? 1 : 0;
          if (aIsCurrent !== bIsCurrent) return bIsCurrent - aIsCurrent;
          
          // Then by role (admin → manager → standard)
          const aRoleOrder = roleOrder[a.role] ?? 99;
          const bRoleOrder = roleOrder[b.role] ?? 99;
          if (aRoleOrder !== bRoleOrder) return aRoleOrder - bRoleOrder;
          
          // Then alphabetically by display name (using same logic as formatUserDisplayName)
          let aDisplayName = a.user_name || 'User';
          if (a.first_name && a.last_name) {
            aDisplayName = `${a.first_name} ${a.last_name}`;
          } else if (a.first_name) {
            aDisplayName = a.first_name;
          } else if (a.last_name) {
            aDisplayName = a.last_name;
          }
          
          let bDisplayName = b.user_name || 'User';
          if (b.first_name && b.last_name) {
            bDisplayName = `${b.first_name} ${b.last_name}`;
          } else if (b.first_name) {
            bDisplayName = b.first_name;
          } else if (b.last_name) {
            bDisplayName = b.last_name;
          }
          
          return aDisplayName.localeCompare(bDisplayName);
        });
        
        sortedUsers.forEach(user => {
          html += renderUserRow(user, user.role, counts, limits);
        });
        
        html += '</tbody></table></div>';
      }
      html += '</div>';
      
      usersContainer.innerHTML = html;
      
      // Only attach listeners once
      if (!listenersAttached) {
        attachUserEventListeners();
        listenersAttached = true;
      }
    }
    
    /**
     * Render single user table row
     */
    function renderUserRow(user, role, counts, limits) {
      const currentUserId = (typeof window.heirgaprDashboard !== 'undefined' && window.heirgaprDashboard.currentUserId) ? parseInt(window.heirgaprDashboard.currentUserId) : 0;
      const userId = parseInt(user.id);
      const isCurrentUser = userId === currentUserId;
      
      // Build display name using the same logic as comments
      let displayName = formatUserDisplayName(user);
      
      let html = `<tr data-user-id="${user.id}" data-is-current-user="${isCurrentUser}" class="heirgapr-user-row">`;
      html += `<td class="heirgapr-user-col-name"><div class="heirgapr-user-name" title="${escapeHtml(user.email)}">${escapeHtml(displayName)}</div>`;
      
      // Add badge for restrictions or blocks (after user name, below it)
      if (user.is_blocked) {
        html += `<div class="heirgapr-user-badge heirgapr-user-badge-blocked">Blocked</div>`;
      } else if (user.is_restricted) {
        html += `<div class="heirgapr-user-badge heirgapr-user-badge-restricted">Restricted</div>`;
      }
      
      if (isCurrentUser) html += '<span class="heirgapr-user-current-indicator" style="color:green; font-weight:bold;">(you)</span>';
      html += '</td>';
      
      html += `<td class="heirgapr-user-col-email">${user.email}</td>`;
      
      html += '<td class="heirgapr-user-col-indicator heirgapr-text-center">';
      if (!isCurrentUser) {
        const invisibleClass = user.has_custom_capabilities ? '' : ' heirgapr-invisible';
        html += `<span class="user-role-custom-indicator${invisibleClass}" data-user-id="${user.id}">*custom</span>`;
      }
      html += '</td>';
      
      html += '<td class="heirgapr-user-col-role heirgapr-text-center">';
      if (!isCurrentUser) {
        html += `<span class="user-role-label" data-user-id="${user.id}" title="Click to change">${heirgaprDashboard.roleDisplayNames[role] || role}</span>`;
        html += `<select class="user-role-select heirgapr-hidden" data-user-id="${user.id}" data-current-role="${role}">`;
        ['admin', 'manager', 'standard'].forEach(r => {
          html += `<option value="${r}" ${role === r ? 'selected' : ''}>${heirgaprDashboard.roleDisplayNames[r]}</option>`;
        });
        html += '</select>';
      } else {
        html += '<span class="heirgapr-user-actions-empty">—</span>';
      }
      html += '</td>';
      
      html += '<td class="heirgapr-user-col-actions heirgapr-text-center">';
      if (!isCurrentUser) {
        html += `<button type="button" class="heirgapr-user-capabilities-btn" data-user-id="${user.id}" title="Edit Capabilities">⚙️</button>`;
        
        // Restrict button (only for standard/manager roles)
        if (role === 'standard' || role === 'manager') {
          html += `<button type="button" class="heirgapr-user-restrict-btn heirgapr-action-btn-sm" data-user-id="${user.id}" title="Manage User Access">Access</button>`;
        }
        
        // Block/Unblock button (hidden for now - use modal instead)
        const isBlocked = user.is_blocked ? true : false;
        const blockButtonClass = isBlocked ? 'heirgapr-user-unblock-btn' : 'heirgapr-user-block-btn';
        const blockButtonText = isBlocked ? 'Unblock' : 'Block';
        const blockButtonTitle = isBlocked ? 'Unblock Gallery Access' : 'Block Gallery Access';
        html += `<button type="button" class="btn btn-secondary heirgapr-action-btn-sm ${blockButtonClass}" data-user-id="${user.id}" title="${blockButtonTitle}" style="display: none;">${blockButtonText}</button>`;
        
        // Only render delete button if user has delete_users capability
        if (heirgaprDashboard.canDeleteUsers) {
          html += `<button type="button" class="btn heirgapr-action-btn-sm heirgapr-user-delete-btn" data-user-id="${user.id}" data-user-name="${user.name || user.email}" data-user-role="${role}" title="Delete User">Delete</button>`;
        }
      } else {
        html += '<span class="heirgapr-user-actions-empty">—</span>';
      }
      html += '</td>';
      
      html += '</tr>';
      return html;
    }
    
    /**
     * Attach event listeners to user management UI
     */
    function attachUserEventListeners() {
      // Label click - show dropdown (event delegation)
      usersContainer.addEventListener('click', (e) => {
        if (e.target.classList.contains('user-role-label')) {
          const userId = e.target.dataset.userId || e.target.closest('[data-user-id]').dataset.userId;
          const select = document.querySelector(`.user-role-select[data-user-id="${userId}"]`);
          if (select) {
            e.target.classList.add('heirgapr-hidden');
            select.classList.remove('heirgapr-hidden');
            select.focus();
          }
        }
        
        // Block/Unblock button
        if (e.target.classList.contains('heirgapr-user-block-btn') || e.target.classList.contains('heirgapr-user-unblock-btn')) {
          const btn = e.target;
          const userId = btn.dataset.userId;
          const isBlocking = btn.classList.contains('heirgapr-user-block-btn');
          const action = isBlocking ? 'block' : 'unblock';
          toggleUserBlockStatus(userId, action);
        }
        
        // Delete button
        if (e.target.classList.contains('heirgapr-user-delete-btn')) {
          const btn = e.target;
          showDeleteUserConfirm(btn.dataset.userId, btn.dataset.userRole, btn.dataset.userName);
        }
      });
      
      // Role change (event delegation)
      usersContainer.addEventListener('change', (e) => {
        if (e.target.classList.contains('user-role-select')) {
          const select = e.target;
          const userId = select.dataset.userId;
          const newRole = select.value;
          const oldRole = select.dataset.currentRole;
          
          if (oldRole === newRole) {
            select.classList.add('heirgapr-hidden');
            const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
            if (label) label.classList.remove('heirgapr-hidden');
            return;
          }
          
          // Show confirmation with role comparison
          showRoleChangeConfirmation(userId, oldRole, newRole, select);
        }
      });
      
      // Escape key
      usersContainer.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && e.target.classList.contains('user-role-select')) {
          e.target.classList.add('heirgapr-hidden');
          const label = document.querySelector(`.user-role-label[data-user-id="${e.target.dataset.userId}"]`);
          if (label) label.classList.remove('heirgapr-hidden');
          e.target.value = e.target.dataset.currentRole;
        }
      });

      // Capabilities button (gear icon)
      usersContainer.addEventListener('click', (e) => {
        if (e.target.classList.contains('heirgapr-user-capabilities-btn')) {
          const userId = e.target.dataset.userId;
          if (userId) {
            openUserCapabilitiesModal(userId);
          }
        }
      });

      // Restrict button (R icon)
      usersContainer.addEventListener('click', (e) => {
        if (e.target.classList.contains('heirgapr-user-restrict-btn')) {
          const userId = e.target.dataset.userId;
          if (userId) {
            openUserRestrictionsModal(userId);
          }
        }
      });
    }
    
    // ========== User Action Functions ==========
    
    /**
     * Show delete user confirmation modal
     */
    function showDeleteUserConfirm(userId, userRole, userName) {
      let message = '<div>';
      if (userRole === 'admin') {
        message += '<div style="background:#fee;border:1px solid #fcc;border-radius:4px;padding:12px;margin-bottom:15px;">';
        message += '<strong style="color:#c33;">🔴 CRITICAL: Deleting an Admin User</strong><br>';
        message += '<span style="color:#c33;font-size:0.9em;">This user has full system access. Deleting them will remove their ability to manage the photo library and users.</span>';
        message += '</div>';
      }
      message += `<p>Delete <strong>${escapeHtml(userName)}</strong>?</p>`;
      message += '<p style="color:#d32f2f;margin-top:12px;"><strong>This action cannot be undone.</strong></p></div>';
      
      showConfirmModal('Delete User', message, () => {
        deleteUser(userId);
      }, 'Delete User', 'Cancel', 'btn-danger');
    }
    
    /**
     * Toggle user block status
     */
    function toggleUserBlockStatus(userId, action) {
      const actionText = action === 'block' ? 'block' : 'unblock';
      const message = action === 'block' 
        ? 'This user will not be able to access the gallery or dashboard, but they can still view shared links.'
        : 'This user will regain access to the gallery.';
      
      showConfirmModal(
        `${actionText.charAt(0).toUpperCase() + actionText.slice(1)} User`,
        message,
        () => {
          const endpoint = action === 'block' ? 'heirgapr_block_user_access' : 'heirgapr_unblock_user_access';
          ajax(endpoint, { user_id: userId })
            .then(data => {
              if (handleAjaxError(data)) return;
              showToast(heirgaprDashboard.i18n.userAdded, 'success');
              loadUsers();
            });
        },
        `${actionText.charAt(0).toUpperCase() + actionText.slice(1)} User`,
        'Cancel',
        false
      );
    }
    
    /**
     * Delete user via AJAX
     */
    function deleteUser(userId) {
      ajax('heirgapr_delete_user', { user_id: userId })
        .then(data => {
          if (handleAjaxError(data)) return;
          if (data.success) {
            showToast(heirgaprDashboard.i18n.userDeleted, 'success');
            loadUsers();
          }
        })
        .catch(() => showToast('Network error', 'error'));
    }
    
    /**
     * Show role change confirmation with capability comparison
     */
    function showRoleChangeConfirmation(userId, oldRole, newRole, select) {
      const title = 'Change User Role?';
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
      
      message += `<p class="heirgapr-role-comparison-title">Change role from <strong>${heirgaprDashboard.roleDisplayNames[oldRole]}</strong> to <strong>${heirgaprDashboard.roleDisplayNames[newRole]}</strong>?</p>`;
      
      message += `<table class="heirgapr-role-comparison-table">`;
      message += `<thead><tr><th>Capability</th><th>${oldRole}</th><th>${newRole}</th></tr></thead>`;
      message += `<tbody>`;
      
      // Iterate through capabilities in definition order (not alphabetical)
      const capKeys = Object.keys(oldCaps);
      
      for (const cap of capKeys) {
        const capName = capabilityDisplayNames[cap] || cap.replace(/_/g, ' ').replace(/\b\w/g, l => l.toUpperCase());
        const displayName = capName;
        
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
      
      // Store reference to label before modal opens
      let label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
      
      showConfirmModal(title, message, () => {
        updateUserRole(userId, newRole, select);
      },
    'Change Role', 'Cancel', 'btn-primary', null, () => {
      // Re-query label in case DOM changed
      if (!label) {
        label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
      }
      
      // Revert: hide dropdown, show label, reset value
      select.classList.add('heirgapr-hidden');
      select.value = select.dataset.currentRole;  // Reset dropdown to original role
      
      if (label) {
        // Restore label text to ORIGINAL role name (not the new one)
        label.textContent = heirgaprDashboard.roleDisplayNames[oldRole] || oldRole;
        // Ensure label has correct classes for click handler to work
        label.classList.remove('heirgapr-hidden');
        label.classList.add('user-role-label');  // Ensure this class exists for click handler
        // Show the label with inline style override
        label.style.display = 'inline-block';
      }
    }
    );
    }
    
    /**
     * Update user role via AJAX
     */
    function updateUserRole(userId, newRole, select) {
      ajax('heirgapr_update_user_role', { user_id: userId, role: newRole })
        .then(data => {
          if (handleAjaxError(data)) {
            select.classList.add('heirgapr-hidden');
            const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
            if (label) label.classList.remove('heirgapr-hidden');
            select.value = select.dataset.currentRole;
            return;
          }
          if (data.success) {
            showToast(heirgaprDashboard.i18n.roleUpdated, 'success');
            loadUsers();
          }
        })
        .catch(() => {
          showToast('Network error', 'error');
          select.classList.add('heirgapr-hidden');
          const label = document.querySelector(`.user-role-label[data-user-id="${userId}"]`);
          if (label) label.classList.remove('heirgapr-hidden');
          select.value = select.dataset.currentRole;
        });
    }
    
    /**
     * Show add user modal form
     */
    function showAddUserModal() {
      const body = `
        <form id="heirgapr-add-user-form" class="heirgapr-modal-form">
          <div class="heirgapr-form-group">
            <label>Email Address <span style="color:#ef4444;">*</span></label>
            <input type="email" id="heirgapr-new-user-email" class="heirgapr-input" required placeholder="user@example.com" />
          </div>
          
          <div class="heirgapr-form-row">
            <div class="heirgapr-form-group">
              <label>First Name</label>
              <input type="text" id="heirgapr-new-user-first-name" class="heirgapr-input" placeholder="John" />
            </div>
            <div class="heirgapr-form-group">
              <label>Last Name</label>
              <input type="text" id="heirgapr-new-user-last-name" class="heirgapr-input" placeholder="Doe" />
            </div>
          </div>
          
          <div class="heirgapr-form-group">
            <label>Role <span style="color:#ef4444;">*</span></label>
            <select id="heirgapr-user-role" class="heirgapr-select" required>
              <option value="standard" selected>Standard — View, like, comment, share</option>
              <option value="manager">Manager — Upload, edit, delete, manage albums</option>
              <option value="admin">Admin — Full control of gallery and members</option>
            </select>
            <p style="margin-top:6px; font-size:12px; color:#666;">Choose the level of access this user will have</p>
          </div>
        </form>
      `;
      
      let addUserModal = showModal('Add New User', body, () => {
        const form = document.getElementById('heirgapr-add-user-form');
        if (!form.checkValidity()) {
          form.querySelectorAll('input:invalid').forEach(input => input.classList.add('heirgapr-form-error'));
          showToast(heirgaprDashboard.i18n.requiredFields, { type: 'error' });
          return false;
        }
        
        addUser(
          document.getElementById('heirgapr-new-user-email').value.trim(),
          document.getElementById('heirgapr-user-role').value,
          document.getElementById('heirgapr-new-user-first-name').value.trim(),
          document.getElementById('heirgapr-new-user-last-name').value.trim(),
          addUserModal
        );
        return false;
      }, 'Add User', 'Cancel', 'btn-primary');
      
      setTimeout(() => document.getElementById('heirgapr-new-user-email')?.focus(), 300);
    }
    
    /**
     * Add user via AJAX
     */
    function addUser(email, role, firstName, lastName, modalElement) {
      ajax('heirgapr_add_user', { 
        email, 
        role, 
        first_name: firstName || '', 
        last_name: lastName || '' 
      })
        .then(res => {
          if (handleAjaxError(res)) return;
          if (res.success) {
            showToast(heirgaprDashboard.i18n.userAdded, 'success');
            // Close and remove the specific modal that was passed in
            if (modalElement && modalElement.remove) {
              // Add fade-out animation before removing
              modalElement.classList.remove('show');
              setTimeout(() => {
                if (modalElement.parentNode) {
                  modalElement.remove();
                }
              }, 200);
            }
            loadUsers();
          } else {
            showToast('Error: ' + (res.data?.message || 'Failed to add user'), 'error');
            const emailInput = document.getElementById('heirgapr-new-user-email');
            if (emailInput && res.data?.message?.toLowerCase().includes('email')) {
              emailInput.classList.add('is-invalid');
              emailInput.focus();
            }
          }
        })
        .catch(() => showToast('Network error', 'error'));
    }
    
    /**
     * Load and render access requests
     */
    function loadAccessRequests() {
      ajax('heirgapr_get_access_requests')
        .then(data => {
          if (data.success && data.data && data.data.length > 0) {
            renderAccessRequests(data.data);
          } else {
            accessRequestsContainer.innerHTML = '<p class="heirgapr-access-requests-empty">No pending access requests</p>';
          }
        })
        .catch(err => {
          accessRequestsContainer.innerHTML = '<p style="color:#ef4444;">Error loading access requests</p>';
        });
    }
    
    /**
     * Render access requests table
     */
    function renderAccessRequests(requests) {
      let html = '<h3 class="heirgapr-access-requests-title">Pending Access Requests (' + requests.length + ')</h3>';
      html += '<p class="heirgapr-access-requests-description">Approving a user will create their account with standard access, allowing them to instantly view and engage with the gallery. To assign them higher permissions, use the All Users table below.</p>';
      html += '<table class="heirgapr-access-requests-table"><tr class="heirgapr-access-requests-header">';
      html += '<th class="heirgapr-access-requests-header-cell">Name</th>';
      html += '<th class="heirgapr-access-requests-header-cell">Email</th>';
      html += '<th class="heirgapr-access-requests-header-cell">Requested</th>';
      html += '<th class="heirgapr-access-requests-header-cell heirgapr-access-requests-header-cell--center">Status</th>';
      html += '<th class="heirgapr-access-requests-header-cell heirgapr-access-requests-header-cell--center"></th>';
      html += '</tr>';
      
      requests.forEach((req, idx) => {
        const expandId = 'heirgapr-req-expand-' + req.id;
        html += '<tr class="heirgapr-access-request-row" data-request-id="' + req.id + '">';
        html += '<td class="heirgapr-access-request-cell heirgapr-access-request-name">' + escapeHtml(req.name) + '</td>';
        html += '<td class="heirgapr-access-request-cell heirgapr-access-request-email">' + escapeHtml(req.email) + '</td>';
        html += '<td class="heirgapr-access-request-cell heirgapr-access-request-date">' + (req.requested_at ? new Date(req.requested_at.replace(' ', 'T')).toLocaleDateString() : 'N/A') + '</td>';
        html += '<td class="heirgapr-access-request-cell heirgapr-access-request-actions">';
        html += `<label class="heirgapr-access-request-toggle heirgapr-toggle">`;
        html += `<input type="checkbox" class="heirgapr-toggle-input" data-request-id="${req.id}" />`;
        html += '<span class="heirgapr-toggle-slider"></span></label></td>';
        html += '<td class="heirgapr-access-request-cell heirgapr-access-request-actions">';
        html += `<button class="heirgapr-access-request-details-btn" data-expand-id="${expandId}">View Details</button>`;
        html += '</td></tr>';
        
        html += '<tr class="heirgapr-access-request-detail-row" id="' + expandId + '">';
        html += '<td colspan="5" class="heirgapr-access-request-detail-cell"><div>';
        html += '<p class="heirgapr-access-request-detail-label heirgapr-access-request-detail-email-label" style="display:none;">Email:</p>';
        html += '<p class="heirgapr-access-request-detail-value heirgapr-access-request-detail-email-value" style="display:none;">' + escapeHtml(req.email) + '</p>';
        html += '<p class="heirgapr-access-request-detail-label">Why they need access:</p>';
        html += '<p class="heirgapr-access-request-detail-value">' + escapeHtml(req.reason) + '</p>';
        if (req.relationship) {
          html += '<p class="heirgapr-access-request-detail-label">Their connection:</p>';
          html += '<p class="heirgapr-access-request-detail-value">' + escapeHtml(req.relationship) + '</p>';
        }
        html += '</div></td></tr>';
      });
      
      html += '</table>';
      accessRequestsContainer.innerHTML = html;
      
      // Attach event listeners to detail toggle buttons
      document.querySelectorAll('.heirgapr-access-request-details-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          const expandId = btn.getAttribute('data-expand-id');
          if (expandId) {
            const detailRow = document.getElementById(expandId);
            if (detailRow) {
              detailRow.classList.toggle('active');
            }
          }
        });
      });
      
      // Attach event listeners to approval toggles
      document.querySelectorAll('.heirgapr-access-request-toggle .heirgapr-toggle-input').forEach(checkbox => {
        checkbox.addEventListener('change', (e) => {
          const requestId = checkbox.getAttribute('data-request-id');
          if (requestId) {
            if (e.target.checked) {
              // User checked it - prompt for role and only check if approved
              checkbox.checked = false; // Reset while prompting
              window.approveAccessRequest(parseInt(requestId), checkbox);
            } else {
              // User unchecked it - deny the request
              window.denyAccessRequest(parseInt(requestId));
            }
          }
        });
      });
    }
  }
  
  // ========================================
  // SETTINGS (Admin Only)
  // ========================================
  
  function initializeSettings() {
    // ==========================================
    // SETTINGS TAB SWITCHER - Works with data-heirloom-toggle="tab"
    // ==========================================
    try {
      const tabClickHandler = (e) => {
        // Look for heirgapr-settings-nav-link buttons within settings nav
        const button = e.target.closest('.heirgapr-settings-tab-nav .heirgapr-settings-nav-link');
        
        if (!button) {
          return;
        }
        
        // Prevent default behavior
        e.preventDefault();
        
        // Get target panel ID from data-heirloom-target
        const targetSelector = button.getAttribute('data-heirloom-target');
        if (!targetSelector) {
          return;
        }
        
        const targetPanel = document.querySelector(targetSelector);
        if (!targetPanel) {
          return;
        }
        
        // Remove active class from all nav buttons in the settings nav
        const allButtons = document.querySelectorAll('.heirgapr-settings-tab-nav .heirgapr-settings-nav-link');
        allButtons.forEach(btn => btn.classList.remove('active'));
        
        // Add active class to clicked button
        button.classList.add('active');
        
        // Hide all settings panels (only .heirgapr-settings-group)
        const allPanels = document.querySelectorAll('.heirgapr-settings-group');
        allPanels.forEach(panel => {
          panel.classList.remove('active');
          panel.style.display = 'none';
        });
        
        // Show target panel
        targetPanel.classList.add('active');
        targetPanel.style.display = 'block';
        
        // Load settings for the new panel
        setTimeout(() => {
          loadSettings();
          // Re-attach listener to share expiration if it's now visible
          const shareExpirationSelect = document.getElementById('heirgapr-share-expiration-days');
          if (shareExpirationSelect && !shareExpirationSelect._hasListener) {
            shareExpirationSelect.addEventListener('change', saveSettings);
            shareExpirationSelect._hasListener = true;
          }
        }, 100);
      };
      
      document.addEventListener('click', tabClickHandler, false);
    } catch (err) {
    }
    
    // ==========================================
    // SETTINGS PANEL INITIALIZATION
    // ==========================================
    let settingsPanel, exifAutoPopulateCheckbox, enableSharingCheckbox, enableImageRecoveryCheckbox;
    let enableLikesCheckbox, enableCommentsCheckbox, maxUploadBatchSelect, maxFileSizeSelect;
    let imagesPerLoadSelect, analyticsItemsPerLoadSelect, emptyFieldDisplaySelect, fieldHintLayoutSelect;
    let showBreadcrumbsCheckbox, showGalleryFiltersCheckbox, showGalleryFooterCheckbox, showHeirloomCreditCheckbox, gallerySortOrderSelect;
    let redirectUsersOnLoginCheckbox;
    let visibilityPrivateBtn, visibilityPublicBtn, galleryPageUrlInput;
    let visibility = 'private';  // Module-level visibility state for use in saveSettings()
    let galleryPageId = 0;  // Module-level for use in saveSettings()
    let dashboardPageId = 0;  // Module-level for use in saveSettings()
    let currentShareExpiration = 0;  // Module-level for use in saveSettings()
    let forceOverride = false;  // Module-level for use in saveSettings()
    
    try {
      settingsPanel = document.getElementById('settings-panel');
      exifAutoPopulateCheckbox = document.getElementById('heirgapr-exif-auto-populate');
      enableSharingCheckbox = document.getElementById('heirgapr-enable-sharing');
      enableImageRecoveryCheckbox = document.getElementById('heirgapr-enable-image-recovery');
      enableLikesCheckbox = document.getElementById('heirgapr-enable-likes');
      enableCommentsCheckbox = document.getElementById('heirgapr-enable-comments');
      maxUploadBatchSelect = document.getElementById('heirgapr-max-upload-batch');
      maxFileSizeSelect = document.getElementById('heirgapr-max-file-size');
      imagesPerLoadSelect = document.getElementById('heirgapr-images-per-load');
      analyticsItemsPerLoadSelect = document.getElementById('heirgapr-analytics-items-per-load');
      emptyFieldDisplaySelect = document.getElementById('heirgapr-empty-field-display');
      fieldHintLayoutSelect = document.getElementById('heirgapr-field-hint-layout');
      showBreadcrumbsCheckbox = document.getElementById('heirgapr-show-breadcrumbs');
      showGalleryFiltersCheckbox = document.getElementById('heirgapr-show-gallery-filters');
      showGalleryFooterCheckbox = document.getElementById('heirgapr-show-gallery-footer');
      showHeirloomCreditCheckbox = document.getElementById('heirgapr-show-heirloom-credit');
      gallerySortOrderSelect = document.getElementById('heirgapr-gallery-sort-order');
      redirectUsersOnLoginCheckbox = document.getElementById('heirgapr-redirect-users-on-login');
      

      
      visibilityPrivateBtn = document.getElementById('heirgapr-visibility-private-btn');
      visibilityPublicBtn = document.getElementById('heirgapr-visibility-public-btn');
      // NOTE: Don't cache shareExpirationSelect - query for it dynamically since it's in a tab that's not active at init
    } catch (err) {
      console.error('[Settings] Initialization error:', err);
      // Settings initialization failed - continue without initializing
    }
    
    if (!exifAutoPopulateCheckbox) return;
    
    let originalStates = {
      exifAutoPopulate: false,
      enableSharing: true,
      enableImageRecovery: false,
      enableLikes: true,
      enableComments: true,
      maxUploadBatch: '0',
      maxFileSize: '32',
      imagesPerLoad: '60',
      visibility: 'private',
      galleryPageId: '0',
      shareExpirationDays: '30',
      emptyFieldDisplay: 'show_dash',
      showBreadcrumbs: true,
      showGalleryFilters: true,
      showGalleryFooter: true,
      showHeirloomCredit: true,
      gallerySortOrder: 'post_date_desc',
      redirectUsersOnLogin: true
    };
    
    loadSettings();
    
    exifAutoPopulateCheckbox?.addEventListener('change', saveSettings);
    enableSharingCheckbox?.addEventListener('change', function() {
      // Sync banner toggle and state when settings checkbox changes
      const bannerToggle = document.getElementById('heirgapr-sharing-toggle');
      const banner = document.getElementById('heirgapr-sharing-disabled-banner');
      if (bannerToggle) {
        bannerToggle.checked = this.checked;
      }
      if (banner) {
        banner.classList.toggle('heirgapr-sharing-enabled', this.checked);
      }
      
      // Update toggle text
      const toggleText = document.getElementById('heirgapr-sharing-toggle-text');
      if (toggleText) {
        toggleText.textContent = this.checked ? 'Disable Sharing' : 'Enable Sharing';
      }
      
      // Update heirgaprDashboard state
      if (typeof heirgaprDashboard !== 'undefined') {
        heirgaprDashboard.sharingEnabled = this.checked;
      }
      
      // Update share button visibility
      if (typeof window.updateShareButtonVisibility === 'function') {
        window.updateShareButtonVisibility();
      }
      
      saveSettings();
    });
    enableImageRecoveryCheckbox?.addEventListener('change', saveSettings);
    enableLikesCheckbox?.addEventListener('change', saveSettings);
    enableCommentsCheckbox?.addEventListener('change', saveSettings);
    maxUploadBatchSelect?.addEventListener('change', saveSettings);
    maxFileSizeSelect?.addEventListener('change', saveSettings);
    imagesPerLoadSelect?.addEventListener('change', saveSettings);
    analyticsItemsPerLoadSelect?.addEventListener('change', saveSettings);
    
    // Appearance settings listeners
    emptyFieldDisplaySelect?.addEventListener('change', saveSettings);
    fieldHintLayoutSelect?.addEventListener('change', saveSettings);
    showBreadcrumbsCheckbox?.addEventListener('change', saveSettings);
    showGalleryFiltersCheckbox?.addEventListener('change', saveSettings);
    showGalleryFooterCheckbox?.addEventListener('change', saveSettings);
    showHeirloomCreditCheckbox?.addEventListener('change', saveSettings);
    gallerySortOrderSelect?.addEventListener('change', saveSettings);
    if (redirectUsersOnLoginCheckbox) {
      redirectUsersOnLoginCheckbox.addEventListener('change', saveSettings);

    } else {
      console.warn('[Settings] redirect-users-on-login checkbox not found - cannot attach listener');
    }
    
    // Set up dependency handling for settings with depends_on relationships
    setupSettingDependencies();
    
    // NOTE: Share expiration listener added dynamically by attachShareExpirationListener()
    // NOTE: Appearance settings listeners all attached above
    
    // Attach listener to share expiration dynamically when it exists
    const attachShareExpirationListener = () => {
      const shareExpirationSelect = document.getElementById('heirgapr-share-expiration-days');
      if (shareExpirationSelect && !shareExpirationSelect._hasListener) {
        shareExpirationSelect.addEventListener('change', saveSettings);
        shareExpirationSelect._hasListener = true;
      }
    };
    attachShareExpirationListener();
    // Also try attaching when tabs change
    document.addEventListener('click', (e) => {
      if (e.target.classList.contains('heirgapr-settings-nav-link') && e.target.closest('.heirgapr-settings-tab-nav')) {
        setTimeout(attachShareExpirationListener, 100);
      }
    });
    
    if (visibilityPrivateBtn) {
      visibilityPrivateBtn.addEventListener('click', (e) => {
        e.preventDefault();
        updateVisibility('private');
      });
    }
    
    if (visibilityPublicBtn) {
      visibilityPublicBtn.addEventListener('click', (e) => {
        e.preventDefault();
        // Check actual visibility state, not button styles (which may not be set yet during initial load)
        if (visibility === 'private') {
          showConfirmModal('Make Gallery Public?', 
            '<p>Making your gallery public means anyone with the link can view all photos without logging in.</p><p><strong>Are you sure?</strong></p>',
            () => updateVisibility('public'),
            'Confirm', 'Cancel'
          );
        } else {
          updateVisibility('public');
        }
      });
    }
    
    function setVisibilityButtonStyles(isPublic) {
      if (isPublic) {
        visibilityPrivateBtn.style.borderColor = '#d1d5db';
        visibilityPrivateBtn.style.background = '#ffffff';
        visibilityPrivateBtn.style.color = '#333';
        visibilityPublicBtn.style.borderColor = '#3b82f6';
        visibilityPublicBtn.style.background = '#dbeafe';
        visibilityPublicBtn.style.color = '#1e40af';
      } else {
        visibilityPrivateBtn.style.borderColor = '#3b82f6';
        visibilityPrivateBtn.style.background = '#dbeafe';
        visibilityPrivateBtn.style.color = '#1e40af';
        visibilityPublicBtn.style.borderColor = '#d1d5db';
        visibilityPublicBtn.style.background = '#ffffff';
        visibilityPublicBtn.style.color = '#333';
      }
    }
    
    function updateVisibility(value) {
      const isPublic = value === 'public';
      const previousState = originalStates.visibility;
      setVisibilityButtonStyles(isPublic);
      
      ajax('heirgapr_update_settings', {
        exif_auto_populate: exifAutoPopulateCheckbox?.checked,
        max_upload_batch: maxUploadBatchSelect?.value,
        show_gallery_footer: showGalleryFooterCheckbox?.checked ? 1 : 0,
        show_heirloom_credit: showHeirloomCreditCheckbox?.checked ? 1 : 0,
        gallery_visibility: value
      })
      .then(data => {
        if (handleAjaxError(data)) {
          setVisibilityButtonStyles(previousState === 'public');
          return;
        }
        
        if (data.success) {
          visibility = value;  // Update the visibility state variable
          originalStates.visibility = value;
          showToast(value === 'public' ? 'Gallery is now public' : 'Gallery is now private', 'success');
        } else {
          setVisibilityButtonStyles(previousState === 'public');
          showToast('Error saving settings', 'error');
        }
      })
      .catch(() => {
        setVisibilityButtonStyles(previousState === 'public');
        showToast('Error saving settings', 'error');
      });
    }
    
    // Set up dependency relationships between settings
    // For any setting with depends_on attribute, listen to its parent and sync state
    function setupSettingDependencies() {
      const dependentCheckboxes = document.querySelectorAll('[data-depends-on]');
      
      dependentCheckboxes.forEach(dependent => {
        const parentSettingKey = dependent.getAttribute('data-depends-on');
        const parentCheckbox = document.querySelector(`[data-setting-key="${parentSettingKey}"]`);
        
        if (parentCheckbox && parentCheckbox.type === 'checkbox') {
          // Update dependent state when parent changes
          parentCheckbox.addEventListener('change', function() {
            if (!this.checked) {
              // If parent is unchecked, uncheck and disable dependent
              dependent.checked = false;
              dependent.disabled = true;
            } else {
              // If parent is checked, re-enable dependent
              dependent.disabled = false;
            }
            dependent.dispatchEvent(new Event('change'));
          });
          
          // Set initial disabled state based on parent
          if (!parentCheckbox.checked) {
            dependent.disabled = true;
          }
        }
      });
    }
    
    function loadSettings() {
      ajax('heirgapr_get_settings')
        .then(data => {
          if (data.success) {
            exifAutoPopulateCheckbox.checked = data.data.exif_auto_populate;
            if (enableSharingCheckbox) enableSharingCheckbox.checked = data.data.enable_sharing ?? true;
            enableImageRecoveryCheckbox.checked = data.data.enable_image_recovery;
            if (enableLikesCheckbox) enableLikesCheckbox.checked = data.data.enable_likes ?? true;
            if (enableCommentsCheckbox) enableCommentsCheckbox.checked = data.data.enable_comments ?? true;
            
            // Convert 999999 (pro unlimited) to 0 for UI display
            const batchValue = data.data.max_upload_batch || '0';
            maxUploadBatchSelect.value = (parseInt(batchValue) === 999999) ? '0' : batchValue;
            maxFileSizeSelect.value = data.data.max_file_size || 'server';
            
            // Filter file size options based on server limit
            const serverLimit = data.data.server_file_size_limit;
            if (serverLimit) {
              const allOptions = Array.from(maxFileSizeSelect.options);
              allOptions.forEach(option => {
                const optionValue = option.value;
                if (optionValue === 'server') {
                  option.disabled = false;
                } else {
                  const optionSize = parseInt(optionValue);
                  option.disabled = optionSize > serverLimit;
                }
              });
            }
            
            imagesPerLoadSelect.value = data.data.images_per_load || '60';
            analyticsItemsPerLoadSelect.value = data.data.analytics_items_per_load || '25';
            
            // Query for share expiration dynamically since it's in a hidden tab
            const shareExpirationSelect = document.getElementById('heirgapr-share-expiration-days');
            
            if (shareExpirationSelect) {
              shareExpirationSelect.value = data.data.share_expiration_days || '30';
            }
            
            // Load appearance settings
            const emptyFieldDisplayValue = data.data.empty_field_display || 'show_dash';
            const showBreadcrumbsValue = data.data.show_breadcrumbs !== undefined ? data.data.show_breadcrumbs : true;
            const showGalleryFiltersValue = data.data.show_gallery_filters !== undefined ? data.data.show_gallery_filters : true;
            const showGalleryFooterValue = data.data.show_gallery_footer !== undefined ? data.data.show_gallery_footer : true;
            const showHeirloomCreditValue = data.data.show_heirloom_credit !== undefined ? data.data.show_heirloom_credit : true;
            const gallerySortOrderValue = data.data.gallery_sort_order || 'post_date_desc';
            
            if (emptyFieldDisplaySelect) emptyFieldDisplaySelect.value = emptyFieldDisplayValue;
            if (showBreadcrumbsCheckbox) showBreadcrumbsCheckbox.checked = showBreadcrumbsValue;
            if (showGalleryFiltersCheckbox) showGalleryFiltersCheckbox.checked = showGalleryFiltersValue;
            if (showGalleryFooterCheckbox) showGalleryFooterCheckbox.checked = showGalleryFooterValue;
            if (showHeirloomCreditCheckbox) showHeirloomCreditCheckbox.checked = showHeirloomCreditValue;
            if (redirectUsersOnLoginCheckbox) redirectUsersOnLoginCheckbox.checked = data.data.redirect_users_on_login ?? true;
            if (gallerySortOrderSelect) gallerySortOrderSelect.value = gallerySortOrderValue;
            
            visibility = data.data.gallery_visibility || 'private';
            
            originalStates = {
              exifAutoPopulate: data.data.exif_auto_populate,
              enableSharing: data.data.enable_sharing ?? true,
              enableImageRecovery: data.data.enable_image_recovery,
              enableLikes: data.data.enable_likes ?? true,
              enableComments: data.data.enable_comments ?? true,
              maxUploadBatch: data.data.max_upload_batch || '0',
              maxFileSize: data.data.max_file_size || '32',
              imagesPerLoad: data.data.images_per_load || '60',
              analyticsItemsPerLoad: data.data.analytics_items_per_load || '25',
              visibility: visibility,
              galleryPageId: data.data.gallery_page_id || '0',
              dashboardPageId: data.data.dashboard_page_id || '0',
              galleryHasShortcode: data.data.gallery_has_shortcode,
              dashboardHasShortcode: data.data.dashboard_has_shortcode,
              shareExpirationDays: data.data.share_expiration_days || '30',
              emptyFieldDisplay: emptyFieldDisplayValue,
              showBreadcrumbs: showBreadcrumbsValue,
              showGalleryFilters: showGalleryFiltersValue,
              showGalleryFooter: showGalleryFooterValue,
              showHeirloomCredit: showHeirloomCreditValue,
              gallerySortOrder: gallerySortOrderValue
            };
            
            setVisibilityButtonStyles(visibility === 'public');
            updateUploadLimitText();
          }
        })
        .catch(err => {});
    }
    
    function updateUploadLimitText() {
      const uploadLimitsEl = document.getElementById('heirgapr-upload-limits');
      const batchLimitsEl = document.getElementById('heirgapr-upload-batch-limits');
      if (uploadLimitsEl) {
        const maxMB = maxFileSizeSelect?.value || '32';
        uploadLimitsEl.textContent = 'Supports: JPG, PNG, WebP, GIF • Multiple files • Up to ' + maxMB + 'MB per file';
      }
      if (batchLimitsEl) {
        const maxBatch = maxUploadBatchSelect?.value || '0';
        const displayText = (maxBatch == 0 || parseInt(maxBatch) === 999999) ? 
          'You can upload as many images as you want in each batch' : 
          'You can upload up to ' + maxBatch + ' images per batch';
        batchLimitsEl.textContent = displayText;
      }
    }
    

    function saveSettings(forceOverride = false) {

      
      // Grab current values from DOM for use in AJAX call
      const galleryPageUrlSelect = document.getElementById('heirgapr-gallery-page-url');
      const dashboardPageUrlSelect = document.getElementById('heirgapr-dashboard-page-url');
      const shareExpirationSelect = document.getElementById('heirgapr-share-expiration-days');
      
      galleryPageId = parseInt(galleryPageUrlSelect?.value || '0');
      dashboardPageId = parseInt(dashboardPageUrlSelect?.value || '0');
      currentShareExpiration = shareExpirationSelect?.value || '30';
      
      const prevExif = originalStates.exifAutoPopulate;
      const prevImageRecovery = originalStates.enableImageRecovery;
      const prevSharing = originalStates.enableSharing;
      const prevLikes = originalStates.enableLikes;
      const prevComments = originalStates.enableComments;
      const prevBatch = originalStates.maxUploadBatch;
      const prevFileSize = originalStates.maxFileSize;
      const prevImagesPerLoad = originalStates.imagesPerLoad;
      const prevAnalyticsItemsPerLoad = originalStates.analyticsItemsPerLoad;
      const prevGalleryPageId = originalStates.galleryPageId;
      const prevDashboardPageId = originalStates.dashboardPageId;
      const prevShareExpiration = originalStates.shareExpirationDays;
      const prevEmptyFieldDisplay = originalStates.emptyFieldDisplay;
      const prevShowBreadcrumbs = originalStates.showBreadcrumbs;
      const prevShowGalleryFilters = originalStates.showGalleryFilters;
      const prevGallerySortOrder = originalStates.gallerySortOrder;
      const prevRedirectUsersOnLogin = originalStates.redirectUsersOnLogin;
      

      
      originalStates.exifAutoPopulate = exifAutoPopulateCheckbox?.checked;
      originalStates.enableSharing = enableSharingCheckbox?.checked;
      originalStates.enableImageRecovery = enableImageRecoveryCheckbox?.checked;
      originalStates.enableLikes = enableLikesCheckbox?.checked;
      originalStates.enableComments = enableCommentsCheckbox?.checked;
      originalStates.maxUploadBatch = maxUploadBatchSelect?.value;
      originalStates.maxFileSize = maxFileSizeSelect?.value;
      originalStates.imagesPerLoad = imagesPerLoadSelect?.value;
      originalStates.analyticsItemsPerLoad = analyticsItemsPerLoadSelect?.value;
      originalStates.emptyFieldDisplay = emptyFieldDisplaySelect?.value || 'show_dash';
      originalStates.showBreadcrumbs = showBreadcrumbsCheckbox?.checked ?? true;
      originalStates.showGalleryFilters = showGalleryFiltersCheckbox?.checked ?? true;
      originalStates.gallerySortOrder = gallerySortOrderSelect?.value || 'post_date_desc';
      originalStates.redirectUsersOnLogin = redirectUsersOnLoginCheckbox?.checked ?? true;
      
      ajax('heirgapr_update_settings', {
        exif_auto_populate: exifAutoPopulateCheckbox?.checked ?? false,
        enable_sharing: enableSharingCheckbox?.checked ?? true,
        enable_image_recovery: enableImageRecoveryCheckbox?.checked ?? false,
        enable_likes: enableLikesCheckbox?.checked ?? true,
        enable_comments: enableCommentsCheckbox?.checked ?? true,
        max_upload_batch: maxUploadBatchSelect?.value,
        max_file_size: maxFileSizeSelect?.value,
        images_per_load: imagesPerLoadSelect?.value,
        analytics_items_per_load: analyticsItemsPerLoadSelect?.value,
        empty_field_display: emptyFieldDisplaySelect?.value || 'show_dash',
        field_hint_layout: fieldHintLayoutSelect?.value || 'tooltip',
        show_breadcrumbs: showBreadcrumbsCheckbox?.checked ? 1 : 0,
        show_gallery_filters: showGalleryFiltersCheckbox?.checked ? 1 : 0,
        show_gallery_footer: showGalleryFooterCheckbox?.checked ? 1 : 0,
        show_heirloom_credit: showHeirloomCreditCheckbox?.checked ? 1 : 0,
        gallery_sort_order: gallerySortOrderSelect?.value || 'post_date_desc',
        redirect_users_on_login: redirectUsersOnLoginCheckbox?.checked ? 1 : 0,
        gallery_visibility: visibility,
        gallery_page_id: galleryPageId,
        dashboard_page_id: dashboardPageId,
        share_expiration_days: currentShareExpiration,
        force_override: forceOverride
      })
      .then(data => {

        
        if (!data.success) {
          // Check if this is the page conflict error (more specific than generic error)
          if (data.data?.message && data.data.message.includes('Gallery and Dashboard')) {
            // Show a prominent danger dialog for page conflict
            showConfirmModal(
              '⚠️ Configuration Conflict',
              'Gallery and Dashboard <strong>cannot be on the same page</strong>. This would prevent you from accessing the dashboard to manage your gallery.\n\nPlease select different pages for each.',
              () => {
                // User clicked OK - just close the dialog, values already rolled back
              },
              'Understood',
              null,
              'btn-danger'
            );
          } else {
            // Generic error
            showToast('Error saving settings', 'error');
          }
          exifAutoPopulateCheckbox.checked = prevExif;
          enableSharingCheckbox.checked = prevSharing;
          enableImageRecoveryCheckbox.checked = prevImageRecovery;
          enableLikesCheckbox.checked = prevLikes;
          enableCommentsCheckbox.checked = prevComments;
          maxUploadBatchSelect.value = prevBatch;
          maxFileSizeSelect.value = prevFileSize;
          imagesPerLoadSelect.value = prevImagesPerLoad;
          analyticsItemsPerLoadSelect.value = prevAnalyticsItemsPerLoad;
          if (galleryPageUrlSelect) galleryPageUrlSelect.value = prevGalleryPageId;
          if (dashboardPageUrlSelect) dashboardPageUrlSelect.value = prevDashboardPageId;
          if (shareExpirationSelect) shareExpirationSelect.value = prevShareExpiration;
          if (emptyFieldDisplaySelect) emptyFieldDisplaySelect.value = prevEmptyFieldDisplay;
          if (showBreadcrumbsCheckbox) showBreadcrumbsCheckbox.checked = prevShowBreadcrumbs;
          if (showGalleryFiltersCheckbox) showGalleryFiltersCheckbox.checked = prevShowGalleryFilters;
          if (gallerySortOrderSelect) gallerySortOrderSelect.value = prevGallerySortOrder;
          if (redirectUsersOnLoginCheckbox) redirectUsersOnLoginCheckbox.checked = prevRedirectUsersOnLogin;
          originalStates = { enableFullDates: prevFullDates, exifAutoPopulate: prevExif, enableImageRecovery: prevImageRecovery, enableLikes: prevLikes, enableComments: prevComments, maxUploadBatch: prevBatch, maxFileSize: prevFileSize, imagesPerLoad: prevImagesPerLoad, analyticsItemsPerLoad: prevAnalyticsItemsPerLoad, visibility, galleryPageId: prevGalleryPageId, dashboardPageId: prevDashboardPageId, shareExpirationDays: prevShareExpiration, emptyFieldDisplay: prevEmptyFieldDisplay, showBreadcrumbs: prevShowBreadcrumbs, showGalleryFilters: prevShowGalleryFilters, gallerySortOrder: prevGallerySortOrder, redirectUsersOnLogin: prevRedirectUsersOnLogin };
          return;
        }
        
        if (data.success) {
          showToast(heirgaprDashboard.i18n.settingsSaved, 'success');
          const batchLimitCountEl = document.getElementById('heirgapr-limit-batch-count');
          if (batchLimitCountEl) {
            const batchVal = parseInt(maxUploadBatchSelect?.value || '0');
            batchLimitCountEl.textContent = (batchVal === 0 || batchVal === 999999) ? 'Unlimited' : maxUploadBatchSelect.value;
          }
          updateUploadLimitText();
          
          // Update originalStates with new appearance settings values after successful save
          originalStates.emptyFieldDisplay = emptyFieldDisplaySelect?.value || 'show_dash';
          originalStates.showBreadcrumbs = showBreadcrumbsCheckbox?.checked ?? true;
          originalStates.showGalleryFilters = showGalleryFiltersCheckbox?.checked ?? true;
          originalStates.redirectUsersOnLogin = redirectUsersOnLoginCheckbox?.checked ?? true;
          originalStates.gallerySortOrder = gallerySortOrderSelect?.value || 'post_date_desc';
          
          // Update shortcode status flags
          if (data.data.gallery_has_shortcode !== undefined) {
            originalStates.galleryHasShortcode = data.data.gallery_has_shortcode;
            updateGalleryPageState(data.data.gallery_has_shortcode);
          }
          if (data.data.dashboard_has_shortcode !== undefined) {
            originalStates.dashboardHasShortcode = data.data.dashboard_has_shortcode;
            updateDashboardPageState(data.data.dashboard_has_shortcode);
          }
          
          // If dashboard page changed, redirect to new page
          if (dashboardPageId !== prevDashboardPageId && data.data.redirect_to) {

            setTimeout(() => {
              window.location.href = data.data.redirect_to;
            }, 1000);  // Wait 1 second for toast to display
          }
          
          // Update "← Back to Gallery" link if gallery page ID changed
          if (galleryPageId !== prevGalleryPageId) {
            
            // Try multiple selectors to find the back link
            let backLink = document.querySelector('a[class*="btn"][href*="/gallery"]');
            if (!backLink) {
              backLink = document.querySelector('a.btn-outline-primary[href*="/gallery"]');
            }
            if (!backLink) {
              backLink = document.querySelector('a.btn-primary[href*="/gallery"]');
            }
            if (!backLink) {
              // Fallback: search for any link with "Back to Gallery" text
              const allLinks = document.querySelectorAll('a');
              for (let link of allLinks) {
                if (link.textContent.includes('Back to Gallery')) {
                  backLink = link;
                  break;
                }
              }
            }
            
            if (backLink && data.data?.gallery_page_url) {
              backLink.href = data.data.gallery_page_url;
            }
          }
        } else {
          exifAutoPopulateCheckbox.checked = prevExif;
          enableSharingCheckbox.checked = prevSharing;
          enableImageRecoveryCheckbox.checked = prevImageRecovery;
          maxUploadBatchSelect.value = prevBatch;
          maxFileSizeSelect.value = prevFileSize;
          imagesPerLoadSelect.value = prevImagesPerLoad;
          if (galleryPageUrlSelect) galleryPageUrlSelect.value = prevGalleryPageId;
          if (dashboardPageUrlSelect) dashboardPageUrlSelect.value = prevDashboardPageId;
          if (shareExpirationSelect) shareExpirationSelect.value = prevShareExpiration;
          if (emptyFieldDisplaySelect) emptyFieldDisplaySelect.value = prevEmptyFieldDisplay;
          if (showBreadcrumbsCheckbox) showBreadcrumbsCheckbox.checked = prevShowBreadcrumbs;
          if (showGalleryFiltersCheckbox) showGalleryFiltersCheckbox.checked = prevShowGalleryFilters;
          if (gallerySortOrderSelect) gallerySortOrderSelect.value = prevGallerySortOrder;
          originalStates = { exifAutoPopulate: prevExif, enableSharing: prevSharing, enableImageRecovery: prevImageRecovery, maxUploadBatch: prevBatch, maxFileSize: prevFileSize, imagesPerLoad: prevImagesPerLoad, visibility, galleryPageId: prevGalleryPageId, dashboardPageId: prevDashboardPageId, shareExpirationDays: prevShareExpiration, emptyFieldDisplay: prevEmptyFieldDisplay, showBreadcrumbs: prevShowBreadcrumbs, showGalleryFilters: prevShowGalleryFilters, gallerySortOrder: prevGallerySortOrder };
          showToast('Error saving settings', 'error');
        }
      })
      .catch(() => {
        exifAutoPopulateCheckbox.checked = prevExif;
        enableSharingCheckbox.checked = prevSharing;
        enableImageRecoveryCheckbox.checked = prevImageRecovery;
        maxUploadBatchSelect.value = prevBatch;
        maxFileSizeSelect.value = prevFileSize;
        imagesPerLoadSelect.value = prevImagesPerLoad;
        if (galleryPageUrlSelect) galleryPageUrlSelect.value = prevGalleryPageId;
        if (dashboardPageUrlSelect) dashboardPageUrlSelect.value = prevDashboardPageId;
        if (shareExpirationSelect) shareExpirationSelect.value = prevShareExpiration;
        if (emptyFieldDisplaySelect) emptyFieldDisplaySelect.value = prevEmptyFieldDisplay;
        if (showBreadcrumbsCheckbox) showBreadcrumbsCheckbox.checked = prevShowBreadcrumbs;
        if (showGalleryFiltersCheckbox) showGalleryFiltersCheckbox.checked = prevShowGalleryFilters;
        if (gallerySortOrderSelect) gallerySortOrderSelect.value = prevGallerySortOrder;
        originalStates = { exifAutoPopulate: prevExif, enableSharing: prevSharing, enableImageRecovery: prevImageRecovery, maxUploadBatch: prevBatch, maxFileSize: prevFileSize, imagesPerLoad: prevImagesPerLoad, visibility, galleryPageId: prevGalleryPageId, dashboardPageId: prevDashboardPageId, shareExpirationDays: prevShareExpiration, emptyFieldDisplay: prevEmptyFieldDisplay, showBreadcrumbs: prevShowBreadcrumbs, showGalleryFilters: prevShowGalleryFilters, gallerySortOrder: prevGallerySortOrder };
        showToast(heirgaprDashboard.i18n.networkError, 'error');
      });
    }
    
    // Reset wizard button
    const resetWizardBtn = document.getElementById('heirgapr-reset-wizard-btn');
    if (resetWizardBtn) {
      resetWizardBtn.addEventListener('click', (e) => {
        e.preventDefault();
        if (confirm('Reset the setup wizard? Your gallery pages and settings will remain, but the wizard will appear as incomplete.')) {
          ajax('heirgapr_reset_wizard')
            .then(data => {
              if (data.success) {
                showToast(heirgaprDashboard.i18n.setupWizardReset, 'info', 3000);
                setTimeout(() => location.reload(), 1500);
              } else {
                showToast('Error resetting wizard: ' + (data.message || 'Unknown error'), 'error');
              }
            })
            .catch(error => {
              showToast('Error resetting wizard', 'error');
            });
        }
      });
    }
    
    // Export metadata button
    const exportMetadataBtn = document.getElementById('heirgapr-export-metadata-btn');
    if (exportMetadataBtn) {
      exportMetadataBtn.addEventListener('click', (e) => {
        e.preventDefault();
        exportMetadataBtn.disabled = true;
        const statusEl = document.getElementById('heirgapr-export-status');
        statusEl.textContent = 'Exporting...';
        
        ajax('heirgapr_export_metadata')
          .then(data => {
            if (data.success) {
              const now = new Date().toISOString().split('T')[0];
              const filename = `heirloom-export-${now}.json`;
              const jsonString = JSON.stringify(data.data, null, 2);
              const blob = new Blob([jsonString], { type: 'application/json' });
              const url = URL.createObjectURL(blob);
              const link = document.createElement('a');
              link.href = url;
              link.download = filename;
              document.body.appendChild(link);
              link.click();
              document.body.removeChild(link);
              URL.revokeObjectURL(url);
              
              statusEl.textContent = `✓ Exported ${data.data.total_images} image${data.data.total_images !== 1 ? 's' : ''} successfully!`;
              statusEl.style.color = '#22c55e';
            } else {
              statusEl.textContent = 'Error during export';
              statusEl.style.color = '#ef4444';
            }
            exportMetadataBtn.disabled = false;
          })
          .catch(() => {
            statusEl.textContent = 'Export failed';
            statusEl.style.color = '#ef4444';
            exportMetadataBtn.disabled = false;
          });
      });
    }
    
    // Import metadata button
    const importMetadataInput = document.getElementById('heirgapr-import-metadata-input');
    const importMetadataBtn = document.getElementById('heirgapr-import-metadata-btn');
    if (importMetadataBtn && importMetadataInput) {
      importMetadataBtn.addEventListener('click', (e) => {
        e.preventDefault();
        const file = importMetadataInput.files[0];
        if (!file) {
          showToast(heirgaprDashboard.i18n.pleaseSelectJsonFile, 'error');
          return;
        }

        if (!file.name.endsWith('.json')) {
          showToast(heirgaprDashboard.i18n.invalidJsonFile, 'error');
          return;
        }

        // Read file and parse JSON
        const reader = new FileReader();
        reader.onload = (event) => {
          try {
            const jsonContent = event.target.result;
            const jsonData = JSON.parse(jsonContent);
            
            // Validate JSON structure
            if (!jsonData.images || !Array.isArray(jsonData.images)) {
              showToast(heirgaprDashboard.i18n.invalidExportStructure, 'error');
              return;
            }

            importMetadataBtn.disabled = true;
            showToast(sprintf(heirgaprDashboard.i18n.importingImages, jsonData.images.length), 'info');

            // Send to server
            ajax('heirgapr_import_metadata', { json_data: jsonContent })
              .then(data => {
                importMetadataBtn.disabled = false;
                
                if (data.success) {
                  const imported = data.data.imported || 0;
                  const failed = data.data.failed || 0;
                  const total = data.data.total || 0;
                  
                  if (imported === total) {
                    // Perfect import
                    showToast(sprintf(heirgaprDashboard.i18n.importSuccessful, total), 'success');
                    importMetadataInput.value = '';
                    setTimeout(() => location.reload(), 1500);
                  } else if (imported > 0) {
                    // Partial import
                    const msg = `Imported ${imported}/${total} images (${failed} files missing in originals/ directory)`;
                    showToast(msg, 'warning');
                    importMetadataInput.value = '';
                    setTimeout(() => location.reload(), 1500);
                  } else {
                    // No imports
                    showToast(heirgaprDashboard.i18n.noImagesCouldImport, 'error');
                  }
                } else {
                  showToast(`Import failed: ${data.data?.message || 'Unknown error'}`, 'error');
                }
              })
              .catch((err) => {
                importMetadataBtn.disabled = false;
                showToast('Network error during import', 'error');
              });
          } catch (err) {
            showToast(`Invalid JSON file: ${err.message}`, 'error');
          }
        };
        reader.readAsText(file);
      });
    }
  }

  // ========================================
  // CLEAR ALL DATA (TESTING UTILITY)
  // ========================================

  const clearAllDataBtn = document.getElementById('heirgapr-clear-all-data-btn');
  if (clearAllDataBtn) {
    clearAllDataBtn.addEventListener('click', (e) => {
      e.preventDefault();
      
      // Show modal with two clear options
      const modal = document.createElement('div');
      modal.id = 'heirgapr-clear-options-modal';
      modal.className = 'heirgapr-modal';
      modal.style.display = 'none';
      
      modal.innerHTML = `
        <div class="heirgapr-modal-content">
          <div class="heirgapr-modal-header">
            <h2>Clear Gallery Data</h2>
            <button class="heirgapr-modal-close">&times;</button>
          </div>
          <div class="heirgapr-modal-body">
            <p>Choose what to clear:</p>
            <div style="display: flex; flex-direction: column; gap: 10px; margin-top: 15px;">
              <button id="heirgapr-clear-data-only" class="btn btn-warning" style="text-align: left; padding: 15px;">
                📊 Clear Data Only<br><small>Remove from database, keep files</small>
              </button>
              <button id="heirgapr-clear-data-files" class="btn btn-danger" style="text-align: left; padding: 15px;">
                🗑️ Clear Data + Files<br><small>Remove everything including files</small>
              </button>
              <button id="heirgapr-clear-cancel" class="btn btn-secondary" style="padding: 10px;">
                Cancel
              </button>
            </div>
          </div>
        </div>
      `;
      
      document.body.appendChild(modal);
      modal.style.display = 'flex';
      
      const closeModal = () => {
        modal.remove();
      };
      
      modal.querySelector('.heirgapr-modal-close').addEventListener('click', closeModal);
      modal.querySelector('#heirgapr-clear-cancel').addEventListener('click', closeModal);
      
      // Close on background click
      modal.addEventListener('click', (e) => {
        if (e.target === modal) closeModal();
      });
      
      modal.querySelector('#heirgapr-clear-data-only').addEventListener('click', () => {
        closeModal();
        performClearOperation('data_only');
      });
      
      modal.querySelector('#heirgapr-clear-data-files').addEventListener('click', () => {
        closeModal();
        performClearOperation('data_and_files');
      });
      
      function performClearOperation(mode) {
        clearAllDataBtn.disabled = true;
        const modeLabel = mode === 'data_and_files' ? 'data + files' : 'data only';
        showToast(heirgaprDashboard.i18n.clearing, 'info');

        // Send to server with mode parameter
        ajax('heirgapr_clear_all_data', { mode: mode })
          .then(data => {
            clearAllDataBtn.disabled = false;
            
            if (data.success) {
              const stats = data.data;
              const msg = `✓ Cleared ${stats.deleted_posts} images, ${stats.deleted_files} files, ${stats.deleted_terms} terms`;
              showToast(msg, 'success');
              
              if (stats.errors && stats.errors.length > 0) {
  
                showToast(`Cleared with ${stats.errors.length} warnings (check console)`, 'warning');
              }
              
              // Reload after brief delay
              setTimeout(() => location.reload(), 1500);
            } else {
              showToast(`Clear failed: ${data.data?.message || 'Unknown error'}`, 'error');
            }
          })
          .catch((err) => {
            clearAllDataBtn.disabled = false;
            showToast('Network error during clear operation', 'error');
          });
      }
    });
  }
  
  // ========================================
  // ALBUMS & PEOPLE MANAGEMENT
  // ========================================
  
  function initializeAlbumsPeople() {
    const albumsList = document.getElementById('heirgapr-albums-list');
    const peopleList = document.getElementById('heirgapr-people-list');
    
    if (!albumsList && !peopleList) return;
    
    /**
     * Load albums and people data
     */
    window.loadAlbumsPeople = function() {
      // Fetch albums and people
      ajax('heirgapr_get_albums_people')
      .then(albumsPeopleData => {
        if (albumsPeopleData.success) {
          // Convert albums object to array if needed (PHP serializes filtered arrays as objects)
          const albums = Array.isArray(albumsPeopleData.data.albums) ? albumsPeopleData.data.albums : Object.values(albumsPeopleData.data.albums || {});
          const people = Array.isArray(albumsPeopleData.data.people) ? albumsPeopleData.data.people : Object.values(albumsPeopleData.data.people || {});
          if (albumsList) renderAlbums(albums);
          if (peopleList) renderPeople(people);
          
          // Show "Manage People in Collections" button only if:
          // 1. At least one person exists AND
          // 2. User is NOT restricted (admins/managers only)
          const manageBtn = document.getElementById('heirgapr-manage-collection-people-btn');
          if (manageBtn) {
            const isRestricted = typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isUserRestricted;
            manageBtn.style.display = (people.length > 0 && !isRestricted) ? 'block' : 'none';
          }
        } else {
          if (albumsList) albumsList.innerHTML = '<p style="color:#ef4444;">Error loading albums</p>';
          if (peopleList) peopleList.innerHTML = '<p style="color:#ef4444;">Error loading people</p>';
          
          // Hide button on error
          const manageBtn = document.getElementById('heirgapr-manage-collection-people-btn');
          if (manageBtn) {
            manageBtn.style.display = 'none';
          }
        }
      })
      .catch(() => {
        if (albumsList) albumsList.innerHTML = '<p style="color:#ef4444;">Network error</p>';
        if (peopleList) peopleList.innerHTML = '<p style="color:#ef4444;">Network error</p>';
        
        // Hide button on error
          const manageBtn = document.getElementById('heirgapr-manage-collection-people-btn');
          if (manageBtn) {
            manageBtn.style.display = 'none';
          }
        });
    };
    
    // NOW call it after defining it
    window.loadAlbumsPeople();
    
    // Listen for upload completion and refresh album counts
    document.addEventListener('heirloom:imagesUploaded', (e) => {
      if (typeof window.loadAlbumsPeople === 'function') {
        window.loadAlbumsPeople();
      }
    });
    
    const infoTab = document.getElementById('info-tab');
    if (infoTab) {
      infoTab.addEventListener('click', () => {
        if (typeof updateLimitDisplay === 'function') {
          updateLimitDisplay();
        }
      });
    }
    
    // Event delegation for album buttons
    if (albumsList) {
      albumsList.addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (!btn) return;
        if (btn.classList.contains('heirgapr-share-album-btn')) {
          window.showShareDialog('album', btn.dataset.albumId, btn.dataset.albumName);
        }
        if (btn.classList.contains('heirgapr-edit-album-btn')) {
          window.editAlbum(btn.dataset.albumId, btn.dataset.albumName);
        }
        if (btn.classList.contains('heirgapr-delete-album-btn')) {
          window.deleteAlbum(btn.dataset.albumId, btn.dataset.albumName, btn.dataset.albumCount);
        }
      });
    }
    
    // Event delegation for people buttons
    if (peopleList) {
      peopleList.addEventListener('click', (e) => {
        const btn = e.target.closest('button');
        if (!btn) return;
        if (btn.classList.contains('heirgapr-share-person-btn')) {
          window.showShareDialog('person', btn.dataset.personId, btn.dataset.personName);
        }
        if (btn.classList.contains('heirgapr-edit-person-btn')) {
          window.editPerson(btn.dataset.personId, btn.dataset.personName);
        }
        if (btn.classList.contains('heirgapr-delete-person-btn')) {
          window.deletePerson(btn.dataset.personId, btn.dataset.personName, btn.dataset.personCount);
        }
      });
    }
    
    const addPersonBtn = document.getElementById('heirgapr-add-person-btn');
    if (addPersonBtn) {
      addPersonBtn.addEventListener('click', () => window.addPerson());
    }
    
    const addAlbumBtn = document.getElementById('heirgapr-add-album-btn');
    if (addAlbumBtn) {
      addAlbumBtn.addEventListener('click', () => window.addAlbum());
    }
    
    const manageCollectionPeopleBtn = document.getElementById('heirgapr-manage-collection-people-btn');
    if (manageCollectionPeopleBtn) {
      manageCollectionPeopleBtn.addEventListener('click', () => window.manageCollectionPeople());
    }
    
    
    function renderAlbumsAndPeople(albums, people) {
      if (albumsList) renderAlbums(albums);
      if (peopleList) renderPeople(people);
    }
    
    /**
     * Render albums list
     */
    function renderAlbums(albums) {
      if (!albums.length) {
        albumsList.innerHTML = '<p style="text-align:center;color:#999;">No albums yet</p>';
        return;
      }
      
      albumsList.innerHTML = albums.map(album => {
        let coverHtml = '';
        if (album.cover_image_url) {
          coverHtml = `<div class="heirgapr-album-cover"><img src="${album.cover_image_url}" alt="${album.name}" /></div>`;
        } else {
          coverHtml = `<div class="heirgapr-album-cover"><span>No Cover</span></div>`;
        }
        
        // Check if this is a collection uploads album
        const isCollectionUploads = album.is_collection_uploads;
        
        return `
          <div class="heirgapr-list-item" data-album-id="${album.id}">
            ${coverHtml}
            <div class="heirgapr-list-item-info">
              <span class="heirgapr-list-item-name">${album.name}</span>
              <small class="heirgapr-list-item-count">${album.count} ${album.count === 1 ? 'image' : 'images'}</small>
            </div>
            <div class="heirgapr-list-item-actions">
              ${album.count > 0 && heirgaprDashboard.userCapabilities?.can_manage_albums === '1' ? `<button class="heirgapr-share-album-btn heirgapr-icon-btn" data-album-id="${album.id}" data-album-name="${album.name}" title="Share this album">↗️</button>` : ''}
              <button class="heirgapr-edit-album-btn heirgapr-icon-btn" data-album-id="${album.id}" data-album-name="${album.name}" ${isCollectionUploads ? 'disabled title="Cannot edit default collection album"' : ''}>✏️</button>
              <button class="heirgapr-delete-album-btn heirgapr-icon-btn" data-album-id="${album.id}" data-album-name="${album.name}" data-album-count="${album.count}" ${isCollectionUploads ? 'disabled title="Cannot delete default collection album"' : ''}>🗑️</button>
            </div>
          </div>
        `;
      }).join('');
      
      // Apply disabled state if sharing is off
      if (typeof window.updateShareButtonVisibility === 'function') {
        window.updateShareButtonVisibility();
      }
    }
    
    /**
     * Render people list
     */
    function renderPeople(people) {
      if (!people.length) {
        peopleList.innerHTML = '<p style="text-align:center;color:#999;">No people yet</p>';
        return;
      }
      
      peopleList.innerHTML = people.map(person => {
        let avatarHtml = '';
        if (person.avatar_url) {
          avatarHtml = `<div class="heirgapr-person-avatar" data-person-id="${person.id}"><img src="${person.avatar_url}" alt="${person.name}" /></div>`;
        } else {
          const initials = getPersonInitials(person.first_name, person.last_name, person.name);
          const colorIndex = getConsistentAvatarColorIndex(person.id);
          const variantClass = initials.length === 1 ? 'heirgapr-avatar-placeholder--single-initial' : 'heirgapr-avatar-placeholder--double-initial';
          avatarHtml = `<div class="heirgapr-person-avatar" data-person-id="${person.id}"><div class="heirgapr-avatar-placeholder ${variantClass} heirgapr-avatar-color-${colorIndex}">${initials}</div></div>`;
        }
        
        return `
          <div class="heirgapr-list-item" data-person-id="${person.id}">
            ${avatarHtml}
            <div class="heirgapr-list-item-info">
              <span class="heirgapr-list-item-name">${person.name}</span>
              <small class="heirgapr-list-item-count">${person.count} ${person.count === 1 ? 'tag' : 'tags'}</small>
            </div>
            <div class="heirgapr-list-item-actions">
              ${person.count > 0 && heirgaprDashboard.userCapabilities?.can_manage_albums === '1' ? `<button class="heirgapr-share-person-btn heirgapr-icon-btn" data-person-id="${person.id}" data-person-name="${person.name}" title="Share this person">↗️</button>` : ''}
              <button class="heirgapr-edit-person-btn heirgapr-icon-btn" data-person-id="${person.id}" data-person-name="${person.name}">✏️</button>
              <button class="heirgapr-delete-person-btn heirgapr-icon-btn" data-person-id="${person.id}" data-person-name="${person.name}" data-person-count="${person.count}">🗑️</button>
            </div>
          </div>
        `;
      }).join('');
      
      // Apply disabled state if sharing is off
      if (typeof window.updateShareButtonVisibility === 'function') {
        window.updateShareButtonVisibility();
      }
    }
  }
  
  // ========================================
  // UTILITY FUNCTIONS
  // ========================================
  
  /**
   * Escape HTML special characters
   */
  function escapeHtml(text) {
    const map = {
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#039;'
    };
    return text.replace(/[&<>"']/g, m => map[m]);
  }
  
  /**
   * Get initials for avatar placeholder
   */
  window.getPersonInitials = function(firstName, lastName, displayName) {
    if (firstName && lastName) return (firstName.charAt(0) + lastName.charAt(0)).toUpperCase();
    if (firstName) return firstName.charAt(0).toUpperCase();
    if (lastName) return lastName.charAt(0).toUpperCase();
    if (displayName) return displayName.charAt(0).toUpperCase();
    return '?';
  };
  
  /**
   * Generate consistent avatar color class index based on ID
   */
  function getConsistentAvatarColorIndex(termId) {
    const hash = (termId * 73856093) ^ 19349663;
    return (Math.abs(hash) % 32) + 1;
  }
  
  // ========================================
  // WINDOW FUNCTIONS (for onclick handlers)
  // ========================================
  
  /**
   * Show add album modal
   */
  window.addAlbum = function() {
    window.editAlbum(null, null);
  };
  
  /**
   * Show album modal for both add and edit
   */
  window.editAlbum = function(albumId, currentName) {
    const isEditMode = !!albumId;
    
    if (isEditMode) {
      // Fetch album metadata for edit mode
      ajax('heirgapr_get_album_meta', { album_id: albumId })
      .then(data => {
        if (handleAjaxError(data)) return;
        _renderAlbumForm(albumId, data.data);
      })
      .catch(err => {
        showToast('Error loading album details', {type: 'error'});
      });
    } else {
      // For add mode, use empty defaults
      _renderAlbumForm(null, {
        name: '',
        description: '',
        cover_image_id: 0,
        cover_image_url: ''
      });
    }
  };
  
  function _renderAlbumForm(albumId, albumData) {
    const isEditMode = !!albumId;
    const title = isEditMode ? `Edit Album: ${albumData.name}` : 'Add an Album';
    const confirmBtnText = isEditMode ? 'Save' : 'Add Album';
    
    const body = `
      <div class="heirgapr-edit-album-form">
        <!-- Error Message -->
        <div class="heirgapr-confirm-error" style="display: none; padding: 12px; margin-bottom: 12px; background-color: #fee; border: 1px solid #f99; border-radius: 4px; color: #c33; font-size: 14px;"></div>
        
        ${isEditMode ? `
        <!-- Cover Image Display (Edit mode only) -->
        <div class="heirgapr-edit-album-form-section cover-section">
          <label>Album Cover</label>
          <div id="heirgapr-album-cover-display">
            ${albumData.cover_image_url ? `<img src="${albumData.cover_image_url}" alt="Album cover" />` : `<span>Click to select cover image</span>`}
          </div>
          <small>Click image to change</small>
        </div>
        ` : ''}
        
        <!-- Album Name (Required) -->
        <div class="heirgapr-edit-album-form-section">
          <label>Album Name <span style="color:#ef4444;">*</span></label>
          <input type="text" id="heirgapr-album-name-input" value="${albumData.name}" placeholder="Album name" />
        </div>
        
        <!-- Collections (Restricted managers creating new album) - Required for restricted users -->
        ${!isEditMode && heirgaprDashboard.isUserRestricted ? `
        <div class="heirgapr-edit-album-form-section">
          <label>Add to Collections <span style="color:#ef4444;">*</span> <span class="heirgapr-hint-icon" title="Select at least one collection" data-tooltip="Select at least one collection" aria-label="Select at least one collection">?</span></label>
          <div id="heirgapr-album-collections-select" style="display: flex; flex-direction: column; gap: 8px;">
            <!-- Will be populated by JavaScript -->
          </div>
        </div>
        ` : ''}
        
        <!-- Album Description (Optional) -->
        <div class="heirgapr-edit-album-form-section">
          <label>Description</label>
          <textarea id="heirgapr-album-description-input" placeholder="Album description...">${albumData.description}</textarea>
        </div>
      </div>
    `;
    
    // Store current state for cover image selection
    let currentCoverId = albumData.cover_image_id;
    
    // Show modal with validation callback
    const modal = showModal(title, body, (displayError) => {
      const nameInput = document.getElementById('heirgapr-album-name-input');
      const errorDiv = document.querySelector('.heirgapr-confirm-error');
      const descInput = document.getElementById('heirgapr-album-description-input');
      
      // Clear previous errors
      if (errorDiv) {
        errorDiv.textContent = '';
        errorDiv.style.display = 'none';
      }
      nameInput.classList.remove('is-invalid');
      
      // Validate name
      const newName = nameInput.value.trim();
      const maxLen = window.heirgapr_MAX_NAME_LENGTH || 32;
      
      if (!newName) {
        const error = 'Album name is required';
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          // Scroll error into view
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        nameInput.classList.add('is-invalid');
        nameInput.focus();
        return false; // Keep modal open
      }
      
      if (newName.length > maxLen) {
        const error = `Album name cannot exceed ${maxLen} characters`;
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          // Scroll error into view
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        nameInput.classList.add('is-invalid');
        nameInput.focus();
        return false;
      }
      
      // Check for duplicate album name (case-insensitive)
      // In edit mode, exclude the current album from the check
      const albumsList = document.getElementById('heirgapr-albums-list');
      if (albumsList) {
        const existingNames = Array.from(albumsList.querySelectorAll('.heirgapr-list-item-name')).map(el => el.textContent.trim().toLowerCase());
        const newNameLower = newName.toLowerCase();
        
        // If editing, exclude current album name; if adding, check all names
        const isDuplicate = isEditMode 
          ? existingNames.includes(newNameLower) && newNameLower !== albumData.name.toLowerCase()
          : existingNames.includes(newNameLower);
        
        if (isDuplicate) {
          const error = `An album named "${newName}" already exists`;
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          nameInput.classList.add('is-invalid');
          nameInput.focus();
          return false;
        }
      }
      
      const newDescription = descInput.value.trim();
      
      // Validate collections for restricted managers creating new album
      let selectedCollections = [];
      if (!isEditMode && heirgaprDashboard.isUserRestricted) {
        const collectionCheckboxes = document.querySelectorAll('input[name="heirgapr-album-collection"]:checked');
        selectedCollections = Array.from(collectionCheckboxes).map(cb => parseInt(cb.value));
        
        if (selectedCollections.length === 0) {
          const error = 'You must select at least one collection';
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          return false;
        }
      }
      
      if (isEditMode) {
        // Edit mode: send update request
        ajax('heirgapr_edit_album', {
          album_id: albumId,
          name: newName,
          description: newDescription,
          cover_image_id: currentCoverId
        })
        .then(data => {
          if (handleAjaxError(data)) {
            return false;  // handleAjaxError already showed the error modal
          }
          if (data.success) {
            window.loadAlbumsPeople();
            dispatchDataChangeEvent('albumUpdated');
            showToast(heirgaprDashboard.i18n.albumUpdated, {type: 'success'});
            return true; // Close modal
          } else {
            displayError(data.data?.message || 'Failed to update album');
            return false;
          }
        })
        .catch(err => {
          displayError('Network error');
          return false;
        });
      } else {
        // Add mode: create new album
        const albumsList = document.getElementById('heirgapr-albums-list');
        let newItem = null;
        
        // Create optimistic UI
        if (albumsList) {
          const emptyPlaceholder = albumsList.querySelector('[style*="text-align:center"]');
          if (emptyPlaceholder) {
            emptyPlaceholder.remove();
          }
          
          newItem = document.createElement('div');
          newItem.className = 'heirgapr-list-item';
          newItem.style.opacity = '0.6';
          newItem.style.pointerEvents = 'none';
          newItem.innerHTML = `
            <div class="heirgapr-list-item-info">
              <span class="heirgapr-list-item-name">${newName}</span>
              <small class="heirgapr-list-item-count">0 images</small>
            </div>
            <div class="heirgapr-list-item-actions">
              <button class="heirgapr-edit-album-btn heirgapr-icon-btn" disabled>✏️</button>
              <button class="heirgapr-delete-album-btn heirgapr-icon-btn" disabled>🗑️</button>
            </div>
          `;
          albumsList.appendChild(newItem);
        }
        
        showToast(heirgaprDashboard.i18n.creating, {type: 'info'});
        
        ajax('heirgapr_add_album', { 
          album_name: newName,
          description: newDescription,
          collections: selectedCollections
        })
        .then(data => {
          if (handleAjaxError(data)) {
            if (newItem) newItem.remove();
            return false;  // handleAjaxError already showed the error modal
          }
          if (data.success) {
            // Refresh limits and reload albums
            ajax('heirgapr_get_limits', {})
              .then(res => {
                if (res.success && res.data) {
                  window.HEIRLOOM_LIMITS = res.data;
                  // Capabilities button always available
                  // Capabilities button always available
                  if (typeof initializeLimitChecks === 'function') initializeLimitChecks();
                }
              })
              .catch(err => {});
            
            if (typeof window.loadAlbumsPeople === 'function') {
              window.loadAlbumsPeople();
            }
            
            dispatchDataChangeEvent('albumAdded');
            showToast(heirgaprDashboard.i18n.albumCreated, {type: 'success'});
            return true; // Close modal
          } else {
            if (newItem) newItem.remove();
            displayError(data.data?.message || 'Failed to create album');
            return false;
          }
        })
        .catch(err => {
          if (newItem) newItem.remove();
          displayError('Network error');
          return false;
        });
      }
      
      return true;
    }, confirmBtnText, 'Cancel', 'btn-primary');
    
    // Attach event handlers after modal is created
    setTimeout(() => {
      // Populate collections for restricted managers
      if (!isEditMode && heirgaprDashboard.isUserRestricted) {
        const collectionsSelect = document.getElementById('heirgapr-album-collections-select');
        if (collectionsSelect) {
          // Fetch collection details for display
          ajax('heirgapr_get_collections', {})
            .then(data => {
              if (!data.success) {
                console.error('Failed to fetch collections:', data);
                collectionsSelect.innerHTML = '<p style="color: #c33;">Error loading collections</p>';
                return;
              }
              
              const collections = data.data.collections || [];
              
              // Only show collections the user has access to
              const userCollectionIds = heirgaprDashboard.userCollections ? 
                heirgaprDashboard.userCollections.map(c => parseInt(c)) : [];
              
              const userAccessibleCollections = collections.filter(c => userCollectionIds.includes(c.ID));
              
              if (userAccessibleCollections.length === 0) {
                collectionsSelect.innerHTML = '<p style="color: #c33;">No collections available</p>';
                return;
              }
              
              // Create checkboxes for each collection
              collectionsSelect.innerHTML = userAccessibleCollections.map(collection => `
                <div style="display: flex; align-items: center; gap: 8px;">
                  <input type="checkbox" name="heirgapr-album-collection" value="${collection.ID}" id="collection-${collection.ID}" ${userAccessibleCollections.length === 1 ? 'checked disabled' : ''} />
                  <label for="collection-${collection.ID}" style="margin: 0; cursor: ${userAccessibleCollections.length === 1 ? 'default' : 'pointer'};">${escapeHtml(collection.name)}</label>
                </div>
              `).join('');
            })
            .catch(err => {
              console.error('Error loading collections:', err);
              collectionsSelect.innerHTML = '<p style="color: #c33;">Error loading collections</p>';
            });
        }
      }
      
      const coverDisplay = document.getElementById('heirgapr-album-cover-display');
      if (coverDisplay) {
        coverDisplay.addEventListener('click', () => {
          window.showCoverImageDialog(albumId, albumData.name, currentCoverId, (selectedImageId, imageUrl) => {
            currentCoverId = selectedImageId;
            
            // For edit mode, save immediately
            if (isEditMode) {
              const nameInput = document.getElementById('heirgapr-album-name-input');
              const descInput = document.getElementById('heirgapr-album-description-input');
              
              ajax('heirgapr_edit_album', {
                album_id: albumId,
                name: nameInput.value.trim(),
                description: descInput.value.trim(),
                cover_image_id: selectedImageId
              })
              .then(data => {
                if (handleAjaxError(data)) return;
                
                const editCoverDisplay = document.getElementById('heirgapr-album-cover-display');
                if (editCoverDisplay && imageUrl) {
                  editCoverDisplay.innerHTML = `<img src="${imageUrl}" alt="Album cover" style="width:100%;height:100%;object-fit:cover;" />`;
                } else if (editCoverDisplay) {
                  editCoverDisplay.innerHTML = `<span></span>`;
                }
                
                const albumCoverItems = document.querySelectorAll(`[data-album-id="${albumId}"] .heirgapr-album-cover`);
                albumCoverItems.forEach(coverItem => {
                  if (imageUrl) {
                    coverItem.innerHTML = `<img src="${imageUrl}" alt="Album cover" />`;
                  } else {
                    coverItem.innerHTML = `<span>No Cover</span>`;
                  }
                });
              })
              .catch(err => {
                showToast(heirgaprDashboard.i18n.errorSavingCoverImage, {type: 'error'});
              });
            } else {
              // For add mode, just update the display preview
              const editCoverDisplay = document.getElementById('heirgapr-album-cover-display');
              if (editCoverDisplay && imageUrl) {
                editCoverDisplay.innerHTML = `<img src="${imageUrl}" alt="Album cover" style="width:100%;height:100%;object-fit:cover;" />`;
              }
            }
          });
        });
      }
      
      const nameInput = document.getElementById('heirgapr-album-name-input');
      if (nameInput) {
        nameInput.focus();
        if (!isEditMode) {
          nameInput.select();
        }
      }
    }, 50);
  }

  window.showCoverImageDialog = function(albumId, albumName, currentCoverId, onSelect) {
    const body = `
      <div class="heirgapr-cover-dialog-wrapper">
        <!-- Left: Current Cover -->
        <div class="heirgapr-cover-dialog-left">
          <p class="heirgapr-cover-dialog-title">Current Cover</p>
          <div id="heirgapr-cover-current-display" class="heirgapr-cover-current-display"></div>
        </div>
        
        <!-- Right: Gallery Picker -->
        <div class="heirgapr-cover-dialog-right">
          <p class="heirgapr-cover-dialog-title">Select Cover Image</p>
          
          <!-- Controls: Sort & Size -->
          <div class="heirgapr-cover-controls">
            <div class="heirgapr-cover-controls-group">
              <label class="heirgapr-cover-controls-label">Sort</label>
              <select id="heirgapr-cover-sort" class="heirgapr-cover-sort-select">
                <option value="newest">Newest</option>
                <option value="oldest">Oldest</option>
                <option value="year-desc">Year (Newest)</option>
                <option value="year-asc">Year (Oldest)</option>
              </select>
            </div>
            <div class="heirgapr-cover-controls-group">
              <label class="heirgapr-cover-controls-label">Size</label>
              <div class="heirgapr-cover-size-buttons">
                <button class="heirgapr-cover-size-btn" data-size="6">S</button>
                <button class="heirgapr-cover-size-btn" data-size="4">M</button>
                <button class="heirgapr-cover-size-btn heirgapr-cover-size-active" data-size="3">L</button>
              </div>
            </div>
          </div>
          
          <!-- Gallery Grid -->
          <div id="heirgapr-cover-gallery-grid" class="heirgapr-cover-gallery-grid">
            <p style="grid-column:1/-1;text-align:center;color:#999;padding:20px;font-size:13px;">Loading images...</p>
          </div>
          
          <!-- Load More -->
          <button id="heirgapr-cover-load-more" class="heirgapr-cover-load-more" style="display:none;">Load More</button>
        </div>
      </div>
    `;
    
    // Create custom modal with only a Return button
    const coverModal = ModalSystem.create({
      type: 'custom',
      html: `
        <div class="modal-wrapper">
          <div class="modal-dialog" style="max-width: 1000px;">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title">Select Album Cover: ${albumName}</h5>
                <button type="button" class="modal-close heirgapr-cover-close" aria-label="Close">&times;</button>
              </div>
              <div class="modal-body">
                ${body}
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary heirgapr-cover-return">Return</button>
              </div>
            </div>
          </div>
        </div>
      `,
      buttonHandlers: {
        '.heirgapr-cover-close': (closeModal) => closeModal(),
        '.heirgapr-cover-return': (closeModal) => closeModal()
      }
    });
    
    let currentSort = 'newest';
    let currentSize = '3';
    let currentPage = 1;
    
    setTimeout(() => {
      // Find the actual modal wrapper (it's the most recently added one)
      const modalWrappers = document.querySelectorAll('.modal-wrapper');
      const wrapper = modalWrappers[modalWrappers.length - 1];
      
      // Setup backdrop click to close modal
      if (wrapper) {
        wrapper.addEventListener('click', (e) => {
          // Close if clicking on the wrapper (backdrop area), not on modal-content
          if (e.target === wrapper) {
            const closeBtn = wrapper.querySelector('.heirgapr-cover-close');
            if (closeBtn) closeBtn.click();
          }
        });
      }
      
      const currentDisplay = document.getElementById('heirgapr-cover-current-display');
      const galleryGrid = document.getElementById('heirgapr-cover-gallery-grid');
      const sortSelect = document.getElementById('heirgapr-cover-sort');
      const sizeButtons = document.querySelectorAll('.heirgapr-cover-size-btn');
      const loadMoreBtn = document.getElementById('heirgapr-cover-load-more');
      
      // Add reset button to modal footer
      const modalFooter = coverModal?.querySelector('.modal-footer');
      if (modalFooter) {
        const resetBtn = document.createElement('button');
        resetBtn.id = 'heirgapr-cover-reset-btn';
        resetBtn.type = 'button';
        resetBtn.className = 'btn btn-outline-secondary';
        resetBtn.textContent = '↺ Clear Cover';
        resetBtn.style.marginRight = 'auto';
        modalFooter.insertBefore(resetBtn, modalFooter.firstChild);
        
        resetBtn.addEventListener('click', () => {
          if (currentDisplay) {
            currentDisplay.innerHTML = `<span style="color:#999;font-size:13px;">No Cover Selected</span>`;
          }
          // Clear the edit modal display
          const editDisplay = document.getElementById('heirgapr-album-cover-display');
          if (editDisplay) {
            editDisplay.innerHTML = `<span></span>`;
          }
          onSelect(0, '');
        });
      }
      
      // Display current cover
      if (currentCoverId) {
        ajax('heirgapr_get_album_images', { album_id: albumId, page: 1, sort: 'newest' })
        .then(data => {
          if (!handleAjaxError(data) && data.data.images) {
            const currentImage = data.data.images.find(img => img.id === currentCoverId);
            if (currentImage && currentDisplay) {
              currentDisplay.innerHTML = `<img src="${currentImage.thumbnail_url}" alt="Current cover" style="width:100%;height:100%;object-fit:cover;display:block;" />`;
            }
          }
        });
      } else {
        if (currentDisplay) {
          currentDisplay.innerHTML = `<span style="color:#999;font-size:13px;">No Cover Selected</span>`;
        }
      }
      
      // Clear edit modal display if no cover
      const editDisplay = document.getElementById('heirgapr-album-cover-display');
      if (editDisplay && !currentCoverId) {
        editDisplay.innerHTML = `<span></span>`;
      }
      
      // Sort change
      sortSelect.addEventListener('change', (e) => {
        currentSort = e.target.value;
        currentPage = 1;
        galleryGrid.innerHTML = '';
        loadCoverGallery(albumId, currentSort, currentPage, galleryGrid, onSelect, loadMoreBtn, currentSize);
      });
      
      // Size buttons
      sizeButtons.forEach(btn => {
        btn.addEventListener('click', () => {
          sizeButtons.forEach(b => b.classList.remove('heirgapr-cover-size-active'));
          btn.classList.add('heirgapr-cover-size-active');
          
          currentSize = btn.getAttribute('data-size');
          galleryGrid.style.setProperty('--grid-columns', currentSize);
        });
      });
      
      // Load more button
      loadMoreBtn.addEventListener('click', () => {
        currentPage += 1;
        loadCoverGallery(albumId, currentSort, currentPage, galleryGrid, onSelect, loadMoreBtn, currentSize, true);
      });
      
      // Load gallery initially
      currentPage = 1;
      loadCoverGallery(albumId, currentSort, currentPage, galleryGrid, onSelect, loadMoreBtn, currentSize);
    }, 50);
  };

  function loadCoverGallery(albumId, sort, page, gridElement, onSelect, loadMoreBtn, size = '4', isLoadMore = false) {
    ajax('heirgapr_get_album_images', { album_id: albumId, page: page, sort: sort })
    .then(data => {
      if (handleAjaxError(data)) return;
      
      if (!data.data.images || data.data.images.length === 0) {
        if (!isLoadMore) {
          // Hide controls and show friendly message when no images
          const controlsWrapper = document.querySelector('.heirgapr-cover-controls');
          if (controlsWrapper) {
            controlsWrapper.style.display = 'none';
          }
          
          gridElement.innerHTML = `
            <div style="grid-column:1/-1;text-align:center;padding:40px 20px;color:#666;font-size:14px;line-height:1.6;">
              <p style="font-size:16px;font-weight:600;margin-bottom:10px;">No images in this album yet</p>
              <p>Please add some images to this album before selecting a cover image.</p>
            </div>
          `;
        }
        if (loadMoreBtn) loadMoreBtn.style.display = 'none';
        return;
      }
      
      // Show controls when images exist
      const controlsWrapper = document.querySelector('.heirgapr-cover-controls');
      if (controlsWrapper && !isLoadMore) {
        controlsWrapper.style.display = 'flex';
      }
      
      if (!isLoadMore) {
        gridElement.innerHTML = '';
        // Use CSS custom property for dynamic grid size instead of inline styles
        gridElement.style.setProperty('--grid-columns', size);
      }
      
      data.data.images.forEach(image => {
        const imgDiv = document.createElement('div');
        imgDiv.className = 'heirgapr-cover-gallery-item';
        
        const img = document.createElement('img');
        img.src = image.thumbnail_url || image.url;
        img.alt = image.title;
        imgDiv.appendChild(img);
        
        imgDiv.addEventListener('click', () => {
          // Update current display immediately
          const currentDisplay = document.getElementById('heirgapr-cover-current-display');
          if (currentDisplay) {
            currentDisplay.innerHTML = `<img src="${image.thumbnail_url || image.url}" alt="Album cover" style="width:100%;height:100%;object-fit:cover;" />`;
          }
          // Save the selection
          onSelect(image.id, image.thumbnail_url || image.url);
        });
        
        gridElement.appendChild(imgDiv);
      });
      
      // Show/hide load more button
      if (loadMoreBtn) {
        loadMoreBtn.style.display = data.data.has_more ? 'block' : 'none';
      }
    })
    .catch(err => {
      showToast(heirgaprDashboard.i18n.errorLoadingAlbumImages, {type: 'error'});
    });
  }

  
  /**
   * Show delete album confirmation
   */
  window.deleteAlbum = function(id, name, count) {
    const message = count > 0
      ? `<p>This album contains <strong>${count} photo(s)</strong>.</p><p>Deleting it will untag all photos from "<strong>${escapeHtml(name)}</strong>".</p><p style="color:#d32f2f;margin-top:12px;"><strong>This cannot be undone.</strong></p>`
      : `<p>Delete album "<strong>${escapeHtml(name)}</strong>"?</p>`;
    
    showConfirmModal('Delete Album', message, () => {
      // Find the albums list container and album item
      const albumsList = document.getElementById('heirgapr-albums-list');
      if (!albumsList) return;
      
      const albumItem = Array.from(albumsList.querySelectorAll('.heirgapr-list-item')).find(item => {
        const btn = item.querySelector('[data-album-id]');
        return btn && btn.dataset.albumId == id;
      });
      
      // Store the item in case we need to restore it
      const savedHtml = albumItem ? albumItem.outerHTML : null;
      
      // Remove from UI immediately (optimistic update)
      if (albumItem) {
        albumItem.style.opacity = '0.5';
        albumItem.style.pointerEvents = 'none';
      }
      
      // Show immediate feedback
      showToast(heirgaprDashboard.i18n.clearing, 'info');
      
      // Make the AJAX call in background
      ajax('heirgapr_delete_album', { album_id: id, force: 'true' })
      .then(data => {
        if (handleAjaxError(data)) {
          // Restore on error
          if (albumItem && savedHtml) {
            albumItem.outerHTML = savedHtml;
          }
          return;
        }
        
        if (data.success) {
          // Actually remove it from DOM
          if (albumItem) {
            albumItem.remove();
          }
          
          // Refresh limits in background
          ajax('heirgapr_get_limits', {})
            .then(res => {
              if (res.success && res.data) {
                window.HEIRLOOM_LIMITS = res.data;
                if (typeof initializeLimitChecks === 'function') initializeLimitChecks();
              }
            })
            .catch(err => {
              // Error fetching limits
            })
          
          // Reload albums/people to update header count
          if (typeof window.loadAlbumsPeople === 'function') {
            window.loadAlbumsPeople();
          }
          
          // Reload collections to update album counts
          if (typeof window.loadCollections === 'function') {
            window.loadCollections();
          }
          
          dispatchDataChangeEvent('albumDeleted');
          showToast(heirgaprDashboard.i18n.albumDeleted, 'success');
        } else {
          // Restore on error
          if (albumItem) {
            albumItem.style.opacity = '1';
            albumItem.style.pointerEvents = 'auto';
          }
          showToast('Error: ' + (data.data?.message || 'Failed to delete'), 'error');
        }
      })
      .catch(err => {
        // Restore on error
        if (albumItem) {
          albumItem.style.opacity = '1';
          albumItem.style.pointerEvents = 'auto';
        }
        showToast('Network error: ' + (err?.message || 'Failed to delete'), 'error');
      });
    });
  };
  
  /**
   * Show edit person form
   */
  window.editPerson = function(id, currentName) {
    ajax('heirgapr_get_person_meta', { person_id: id })
    .then(data => {
      if (handleAjaxError(data)) return;
      if (!data.success) {
        showModal('Error', '<p class="text-danger">Failed to load person data</p>', null, 'OK', '');
        return;
      }
      
      const personData = data.data;
      const colorIndex = getConsistentAvatarColorIndex(id);
      
      const body = `
        <form id="heirgapr-edit-person-form" class="heirgapr-person-form">
          <!-- Error Message -->
          <div class="heirgapr-confirm-error heirgapr-form-error-box"></div>
          
          <!-- Person Avatar -->
          <div class="heirgapr-avatar-section">
            <label>Person Avatar</label>
            <div id="heirgapr-avatar-container" class="heirgapr-person-avatar-clickable heirgapr-avatar-container">
              <img id="heirgapr-avatar-img" src="" alt="Avatar" />
              <div id="heirgapr-avatar-placeholder" class="heirgapr-avatar-placeholder heirgapr-avatar-placeholder--large">👤</div>
            </div>
            <small>Click to change avatar</small>
          </div>
          
          <div class="heirgapr-person-form-section">
            <label class="heirgapr-form-label">Display Name <span style="color:#ef4444;">*</span></label>
            <input id="heirgapr-edit-display-name" type="text" class="heirgapr-form-input" value="${personData.display_name}" placeholder="Display name" required />
          </div>
          
          <div class="heirgapr-form-grid">
            <div>
              <label class="heirgapr-form-label">First Name</label>
              <input id="heirgapr-edit-first-name" type="text" class="heirgapr-form-input" value="${personData.first_name}" placeholder="First name" />
            </div>
            <div>
              <label class="heirgapr-form-label">Last Name</label>
              <input id="heirgapr-edit-last-name" type="text" class="heirgapr-form-input" value="${personData.last_name}" placeholder="Last name" />
            </div>
          </div>
          
          <div class="heirgapr-person-form-section">
            <label class="heirgapr-form-label">Date of Birth</label>
            <input id="heirgapr-edit-birth-date" type="date" class="heirgapr-form-input" value="${personData.birth_date}" />
          </div>
          
          <div class="heirgapr-person-form-section">
            <label class="heirgapr-form-label">Bio/Information</label>
            <textarea id="heirgapr-edit-bio" class="heirgapr-form-textarea" placeholder="Add biographical information...">${personData.bio}</textarea>
          </div>
          
          <!-- Collections (Restricted Users Only) -->
          ${(typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isUserRestricted) ? `
          <div class="heirgapr-person-form-section">
            <label class="heirgapr-form-label">Collections</label>
            <small style="color: #999; display: block; margin-bottom: 8px;">Select which of your collections this person belongs to</small>
            <div id="heirgapr-edit-person-collections" style="display: flex; flex-direction: column; gap: 8px;">
              <!-- Will be populated by JavaScript -->
            </div>
          </div>
          ` : ''}
        </form>
      `;
      
      showModal(`Edit Person: ${currentName}`, body, (displayError) => {
        const form = document.getElementById('heirgapr-edit-person-form');
        const displayNameInput = document.getElementById('heirgapr-edit-display-name');
        const errorDiv = document.querySelector('.heirgapr-confirm-error');
        
        // Clear previous errors
        if (errorDiv) {
          errorDiv.textContent = '';
          errorDiv.style.display = 'none';
        }
        displayNameInput.classList.remove('is-invalid');
        
        if (!form.checkValidity()) {
          form.querySelectorAll('input:invalid').forEach(input => input.classList.add('is-invalid'));
          const error = 'Display name is required';
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            // Scroll error into view
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          displayNameInput.focus();
          return false;
        }
        
        const displayName = displayNameInput.value.trim();
        const maxLen = window.heirgapr_MAX_NAME_LENGTH || 32;
        
        // Check for empty display name (explicit check after trim)
        if (!displayName) {
          const error = 'Display name is required';
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          displayNameInput.classList.add('is-invalid');
          displayNameInput.focus();
          return false;
        }
        
        if (displayName.length > maxLen) {
          const error = `Display name cannot exceed ${maxLen} characters`;
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            // Scroll error into view
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          displayNameInput.classList.add('is-invalid');
          displayNameInput.focus();
          return false;
        }
        
        // Check for duplicate person display name (case-insensitive, excluding current person)
        const peopleList = document.getElementById('heirgapr-people-list');
        if (peopleList) {
          const existingNames = Array.from(peopleList.querySelectorAll('.heirgapr-list-item-name')).map(el => el.textContent.trim().toLowerCase());
          const newNameLower = displayName.toLowerCase();
          const currentNameLower = currentName.toLowerCase();
          
          // Only flag as duplicate if it's a different name than the current one
          const isDuplicate = newNameLower !== currentNameLower && existingNames.includes(newNameLower);
          
          if (isDuplicate) {
            const error = `A person named "${displayName}" already exists`;
            if (errorDiv) {
              errorDiv.textContent = error;
              errorDiv.style.display = 'block';
              errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            displayNameInput.classList.add('is-invalid');
            displayNameInput.focus();
            return false;
          }
        }
        
        const firstName = document.getElementById('heirgapr-edit-first-name').value.trim();
        const lastName = document.getElementById('heirgapr-edit-last-name').value.trim();
        const birthDate = document.getElementById('heirgapr-edit-birth-date').value;
        const bio = document.getElementById('heirgapr-edit-bio').value.trim();
        
        // For restricted users, also collect selected collections
        let selectedCollections = [];
        const isRestricted = typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isUserRestricted;
        if (isRestricted) {
          const collectionsContainer = document.getElementById('heirgapr-edit-person-collections');
          if (collectionsContainer) {
            selectedCollections = Array.from(collectionsContainer.querySelectorAll('input[type="checkbox"]:checked')).map(cb => parseInt(cb.dataset.collectionId));
          }
        }
        
        ajax('heirgapr_edit_person', {
          person_id: id,
          display_name: displayName,
          first_name: firstName,
          last_name: lastName,
          birth_date: birthDate,
          bio: bio,
          collection_ids: selectedCollections
        })
        .then(data => {
          if (handleAjaxError(data)) {
            displayError(data.data?.message || 'Failed to update');
            // Scroll error into view
            if (errorDiv) {
              errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            return false;
          }
          if (data.success) {
            loadAlbumsPeople();
            showToast('Person updated successfully', 'success');
          } else {
            displayError(data.data?.message || 'Failed to update');
            // Scroll error into view
            if (errorDiv) {
              errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
            return false;
          }
        })
        .catch(err => {
          displayError('Network error');
          // Scroll error into view
          if (errorDiv) {
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          return false;
        });
        
        return true;
      }, 'Save', 'Cancel', 'btn-primary');
      
      setTimeout(() => {
        const avatarContainer = document.getElementById('heirgapr-avatar-container');
        const avatarImg = document.getElementById('heirgapr-avatar-img');
        const avatarPlaceholder = document.getElementById('heirgapr-avatar-placeholder');
        
        if (personData.avatar_url) {
          avatarImg.src = personData.avatar_url;
          avatarImg.style.display = 'block';
          avatarPlaceholder.style.display = 'none';
        } else {
          const initials = getPersonInitials(personData.first_name, personData.last_name, personData.display_name);
          avatarPlaceholder.innerHTML = initials;
          avatarPlaceholder.className = 'heirgapr-avatar-placeholder heirgapr-avatar-placeholder--large heirgapr-avatar-color-' + colorIndex + (initials.length === 1 ? ' heirgapr-avatar-placeholder--single-initial' : ' heirgapr-avatar-placeholder--double-initial');
          avatarPlaceholder.style.display = 'flex';
          avatarImg.style.display = 'none';
        }
        
        if (avatarContainer) {
          avatarContainer.addEventListener('click', () => {
            showAvatarDialog(id, personData.display_name, personData.first_name, personData.last_name, personData.avatar_url, colorIndex, (avatarUrl) => {
              // Update avatar in the edit form immediately
              personData.avatar_url = avatarUrl;
              const avatarImg = document.getElementById('heirgapr-avatar-img');
              const avatarPlaceholder = document.getElementById('heirgapr-avatar-placeholder');
              
              if (avatarUrl) {
                avatarImg.src = avatarUrl;
                avatarImg.style.display = 'block';
                avatarPlaceholder.style.display = 'none';
              } else {
                // Reset to initials
                const initials = getPersonInitials(personData.first_name, personData.last_name, personData.display_name);
                avatarPlaceholder.innerHTML = initials;
                avatarPlaceholder.className = 'heirgapr-avatar-placeholder heirgapr-avatar-placeholder--large heirgapr-avatar-color-' + colorIndex + (initials.length === 1 ? ' heirgapr-avatar-placeholder--single-initial' : ' heirgapr-avatar-placeholder--double-initial');
                avatarPlaceholder.style.display = 'flex';
                avatarImg.style.display = 'none';
              }
            });
          });
        }
        
        // Populate collections for restricted users
        const isRestricted = typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isUserRestricted;
        if (isRestricted) {
          const collectionsContainer = document.getElementById('heirgapr-edit-person-collections');
          if (collectionsContainer) {
            // Fetch the user's accessible collections and the person's current collection memberships
            ajax('heirgapr_get_person_collections', { person_id: id })
              .then(data => {
                if (handleAjaxError(data)) return;
                
                const personCollectionIds = data.data?.collection_ids || [];
                const userCollections = (heirgaprDashboard.userCollections || []).map(c => parseInt(c));
                
                // Render checkboxes for each user collection
                collectionsContainer.innerHTML = userCollections.map(collectionId => {
                  // Find collection name from the accessible collections
                  const checked = personCollectionIds.includes(collectionId) ? 'checked' : '';
                  return `
                    <label class="heirgapr-checkbox-label">
                      <input type="checkbox" data-collection-id="${collectionId}" ${checked} />
                      <span>Collection ${collectionId}</span>
                    </label>
                  `;
                }).join('');
              })
              .catch(err => {
                collectionsContainer.innerHTML = '<p style="color:#ef4444;">Error loading collections</p>';
              });
          }
        }
        
        const input = document.getElementById('heirgapr-edit-display-name');
        if (input) {
          input.focus();
          input.select();
        }
      }, 50);
    })
    .catch(err => {

      showModal('Error', '<p class="text-danger">Failed to load person data</p>', null, 'OK', '');
    });
  };
  
  /**
   * Show add person modal
   */
  window.addPerson = function() {
    const isRestricted = typeof heirgaprDashboard !== 'undefined' && heirgaprDashboard.isUserRestricted;
    
    const body = `
      <form id="heirgapr-add-person-form" class="heirgapr-person-form">
        <!-- Error Message -->
        <div class="heirgapr-confirm-error heirgapr-form-error-box"></div>
        
        <div class="heirgapr-person-form-section">
          <label class="heirgapr-form-label">Display Name <span style="color:#ef4444;">*</span></label>
          <input id="heirgapr-add-display-name" type="text" class="heirgapr-form-input" placeholder="Display name" required />
        </div>
        
        <div class="heirgapr-form-grid">
          <div>
            <label class="heirgapr-form-label">First Name</label>
            <input id="heirgapr-add-first-name" type="text" class="heirgapr-form-input" placeholder="First name" />
          </div>
          <div>
            <label class="heirgapr-form-label">Last Name</label>
            <input id="heirgapr-add-last-name" type="text" class="heirgapr-form-input" placeholder="Last name" />
          </div>
        </div>
        
        <div class="heirgapr-person-form-section">
          <label class="heirgapr-form-label">Date of Birth</label>
          <input id="heirgapr-add-birth-date" type="date" class="heirgapr-form-input" />
        </div>
        
        <div class="heirgapr-person-form-section">
          <label class="heirgapr-form-label">Bio/Information</label>
          <textarea id="heirgapr-add-bio" class="heirgapr-form-textarea" placeholder="Add biographical information..."></textarea>
        </div>
        
        ${!isRestricted ? `
        <div class="heirgapr-person-form-section">
          <label class="heirgapr-checkbox-label">
            <input id="heirgapr-add-to-all-collections" type="checkbox" checked />
            <span>Add to all existing collections</span>
          </label>
          <small style="color: #999; display: block; margin-top: 6px;">If unchecked, you can assign this person to collections later in "Manage People"</small>
        </div>
        ` : `
        <div style="padding: 10px; background: #f0f0f0; border-radius: 4px; font-size: 13px; color: #666;">
          This person will be automatically added to all of your collections.
        </div>
        `}
      </form>
    `;
    
    showModal('Add a Person', body, (displayError) => {
      const form = document.getElementById('heirgapr-add-person-form');
      const errorDiv = document.querySelector('.heirgapr-confirm-error');
      const displayNameInput = document.getElementById('heirgapr-add-display-name');
      displayNameInput.classList.remove('is-invalid');
      
      // Clear previous errors (use style.display for consistency)
      if (errorDiv) {
        errorDiv.textContent = '';
        errorDiv.style.display = 'none';
      }
      
      if (!form.checkValidity()) {
        form.querySelectorAll('input:invalid').forEach(input => input.classList.add('is-invalid'));
        const error = 'Display name is required';
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          // Scroll error into view
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        displayNameInput.focus();
        return false;
      }
      
      const displayName = displayNameInput.value.trim();
      const maxLen = window.heirgapr_MAX_NAME_LENGTH || 32;
      
      if (!displayName) {
        const error = 'Display name is required';
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        displayNameInput.classList.add('is-invalid');
        displayNameInput.focus();
        return false;
      }
      
      if (displayName.length > maxLen) {
        const error = `Display name cannot exceed ${maxLen} characters`;
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          // Scroll error into view
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        displayNameInput.classList.add('is-invalid');
        displayNameInput.focus();
        return false;
      }
      
      // Check for duplicate person display name (case-insensitive)
      const peopleList = document.getElementById('heirgapr-people-list');
      if (peopleList) {
        const existingNames = Array.from(peopleList.querySelectorAll('.heirgapr-list-item-name')).map(el => el.textContent.trim().toLowerCase());
        const newNameLower = displayName.toLowerCase();
        
        if (existingNames.includes(newNameLower)) {
          const error = `A person named "${displayName}" already exists`;
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          displayNameInput.classList.add('is-invalid');
          displayNameInput.focus();
          return false;
        }
      }
      
      const firstName = document.getElementById('heirgapr-add-first-name').value.trim();
      const lastName = document.getElementById('heirgapr-add-last-name').value.trim();
      const birthDate = document.getElementById('heirgapr-add-birth-date').value;
      const bio = document.getElementById('heirgapr-add-bio').value.trim();
      
      // For restricted users, automatically use their collection IDs
      // For unrestricted users, use the checkbox value
      let collectionIds = [];
      if (isRestricted) {
        collectionIds = (heirgaprDashboard.userCollections || []).map(c => parseInt(c));
      } else {
        const addToAllCollections = document.getElementById('heirgapr-add-to-all-collections')?.checked || false;
        collectionIds = addToAllCollections ? 'all' : [];
      }
      
      ajax('heirgapr_add_person', {
        display_name: displayName,
        first_name: firstName,
        last_name: lastName,
        birth_date: birthDate,
        bio: bio,
        collection_ids: collectionIds
      })
      .then(data => {
        if (handleAjaxError(data)) {
          const error = data.data?.message || 'Failed to add person';
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            // Scroll error into view
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          return false;
        }
        if (data.success) {
          ajax('heirgapr_get_limits', {})
            .then(res => {
              if (res.success && res.data) {
                window.HEIRLOOM_LIMITS = res.data;
                if (typeof initializeLimitChecks === 'function') initializeLimitChecks();
              }
            })
            .catch(err => {
              // Error fetching limits
            })
          
          loadAlbumsPeople();
            showToast(heirgaprDashboard.i18n.personAdded, 'success');
        } else {
          const error = data.data?.message || 'Failed to add person';
          if (errorDiv) {
            errorDiv.textContent = error;
            errorDiv.style.display = 'block';
            // Scroll error into view
            errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
          return false;
        }
      })
      .catch(err => {
        const error = 'Network error';
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          // Scroll error into view
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        return false;
      });
      
      return true;
    }, 'Save', 'Cancel', 'btn-primary');
    
    // Setup avatar selector for new person
    setTimeout(() => {
      const avatarContainer = document.getElementById('heirgapr-avatar-container');
      
      if (avatarContainer) {
        avatarContainer.addEventListener('click', () => {
          showToast(heirgaprDashboard.i18n.savePersonFirst, 'info');
        });
      }
      
      const input = document.getElementById('heirgapr-add-display-name');
      if (input) input.focus();
    }, 100);
  };
  
  /**
   * Show rename person modal
   */
  window.renamePerson = function(id, currentName) {
    showRenameModal('Rename Person', 'Enter new name:', currentName, (newName) => {
      if (newName === currentName) return;
      
      ajax('heirgapr_rename_person', { person_id: id, new_name: newName })
      .then(data => {
        if (handleAjaxError(data)) return;
        if (data.success) {
          loadAlbumsPeople();
          showToast(heirgaprDashboard.i18n.personRenamed, 'success');
        } else {
          showModal('Error', `<p class="text-danger">${data.data?.message || 'Failed to rename'}</p>`, null, 'OK', '');
        }
      });
    });
  };
  
  /**
   * Show delete person confirmation
   */
  window.deletePerson = function(id, name, count) {
    const message = count > 0
      ? `<p><strong>${escapeHtml(name)}</strong> is tagged in <strong>${count} photo(s)</strong>.</p><p>Deleting will untag them from all photos.</p><p style="color:#d32f2f;margin-top:12px;"><strong>This cannot be undone.</strong></p>`
      : `<p>Delete <strong>${escapeHtml(name)}</strong>?</p>`;
    
    showConfirmModal('Delete Person', message, () => {
      ajax('heirgapr_delete_person', { person_id: id, force: 'true' })
      .then(data => {
        if (handleAjaxError(data)) return;
        if (data.success) {
          ajax('heirgapr_get_limits', {})
            .then(res => {
              if (res.success && res.data) {
                window.HEIRLOOM_LIMITS = res.data;
                if (typeof initializeLimitChecks === 'function') initializeLimitChecks();
              }
            })
            .catch(err => {
              // Error fetching limits
            })
          
          loadAlbumsPeople();
          showToast(heirgaprDashboard.i18n.personDeleted, 'success');
        } else {
          showToast('Error: ' + (data.data?.message || 'Failed to delete'), 'error');
        }
      });
    });
  };
  
  /**
   * Open "Manage Collection People" modal
   * Shows all collections with toggle for "All People" or "Custom"
   */
  window.manageCollectionPeople = function() {
    // Fetch all collections
    ajax('heirgapr_get_collections', {})
      .then(collectionsData => {
        if (handleAjaxError(collectionsData)) {
          showToast('Error loading collections', 'error');
          return;
        }
        
        const collections = collectionsData.data?.collections || [];
        
        if (collections.length === 0) {
          const body = `<p style="color: #ef4444; font-size: 16px; padding: 12px;">There must be at least one collection in the system to Manage People</p>`;
          showModal('Manage People in Collections', body);
          return;
        }
        
        // Show modal immediately with loading state for counts
        _renderManageCollectionPeopleModal(collections);
        
        // Fetch people counts in background and update table
        collections.forEach(col => {
          const collectionId = parseInt(col.id || col.ID);
          ajax('heirgapr_get_collection_people', { collection_id: collectionId })
            .then(data => {
              if (handleAjaxError(data)) return;
              
              const peopleCount = (data.data?.person_ids || []).length;
              
              // Update by finding the row with matching data attribute
              const row = document.querySelector(`tr[data-collection-id="${collectionId}"]`);
              if (row) {
                const countCell = row.querySelector('.heirgapr-people-count');
                if (countCell) {
                  countCell.textContent = peopleCount;
                }
              }
            })
            .catch(err => {
              // Error loading count, keep loader
            });
        });
      })
      .catch(err => {
        showToast('Error loading collections', 'error');
      });
  };
  
  function _renderManageCollectionPeopleModal(collections) {
    const title = 'Manage People in Collections';
    
    const body = `
      <div class="heirgapr-manage-collection-people-table">
        <table>
          <thead>
            <tr>
              <th>Collection</th>
              <th style="width: 100px;"># People</th>
              <th style="width: 80px;"></th>
            </tr>
          </thead>
          <tbody>
            ${collections.map((col, idx) => {
              return `
              <tr data-collection-id="${col.id || col.ID}">
                <td>${escapeHtml(col.name)}</td>
                <td class="heirgapr-people-count">
                  <span style="display: inline-block; width: 16px; height: 16px; border: 2px solid #ddd; border-top-color: #0073aa; border-radius: 50%; animation: spin 0.6s linear infinite;" title="Loading..."></span>
                  <style>@keyframes spin { to { transform: rotate(360deg); } }</style>
                </td>
                <td>
                  <button class="heirgapr-edit-collection-btn" data-collection-id="${col.id || col.ID}" data-collection-name="${escapeHtml(col.name)}">Edit</button>
                </td>
              </tr>
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;
    
    const modal = showModal(title, body, () => true, 'Close');
    
    // After modal is rendered, attach event listeners to Edit buttons
    setTimeout(() => {
      document.querySelectorAll('.heirgapr-edit-collection-btn').forEach(btn => {
        btn.addEventListener('click', (e) => {
          e.preventDefault();
          const collectionId = parseInt(btn.dataset.collectionId);
          const collectionName = btn.dataset.collectionName;
          
          window.editCollectionPeople(collectionId, collectionName, (updatedCount) => {
            // Update the count in the main modal's table (works even if modal is behind another)
            const row = document.querySelector(`tr[data-collection-id="${collectionId}"]`);
            if (row) {
              const countCell = row.querySelector('.heirgapr-people-count');
              if (countCell && updatedCount !== undefined) {
                countCell.textContent = updatedCount;
              }
            }
          });
        });
      });
    }, 50);
  }
  
  /**
   * Open "Edit Collection People" sub-modal
   * Shows checkboxes for all people in the system to assign to collection
   * @param collectionId Collection ID
   * @param onClose Optional callback when edit modal closes
   */
  window.editCollectionPeople = function(collectionId, collectionName, onClose) {
    // Fetch people and current collection people
    Promise.all([
      ajax('heirgapr_get_people', {}),
      ajax('heirgapr_get_collection_people', { collection_id: collectionId })
    ])
    .then(([peopleData, currentData]) => {
      if (handleAjaxError(peopleData) || handleAjaxError(currentData)) return;
      
      const allPeople = peopleData.data?.people || [];
      const currentPersonIds = (currentData.data?.person_ids || []).map(id => parseInt(id));
      
      _renderEditCollectionPeopleModal(collectionId, collectionName, allPeople, currentPersonIds, onClose);
    })
    .catch(err => {
      showToast('Error loading people', 'error');
    });
  };
  
  function _renderEditCollectionPeopleModal(collectionId, collectionName, allPeople, currentPersonIds, onClose) {
    const title = `Edit Collection People: ${collectionName}`;
    
    const body = `
      <div class="heirgapr-edit-collection-people" style="max-height: 400px; overflow-y: auto;">
        <p style="color: #666; margin-bottom: 12px; font-size: 13px;">Check the people you want to include in this collection:</p>
        
        ${allPeople.length === 0 ? `
          <p style="color: #999; text-align: center; padding: 20px;">No people in system yet. Add some first.</p>
        ` : `
          <div class="heirgapr-people-checklist">
            ${allPeople.map((person, idx) => {
              const bgColor = idx % 2 === 0 ? '#fff' : '#fafafa';
              return `
              <label style="display: flex; align-items: center; padding: 8px 12px; background: ${bgColor}; border-bottom: 1px solid #eee; cursor: pointer;">
                <input type="checkbox" class="heirgapr-person-checkbox" value="${person.id}" ${currentPersonIds.includes(parseInt(person.id)) ? 'checked' : ''} style="margin-right: 10px; cursor: pointer;">
                <span style="flex: 1; font-size: 13px;">${escapeHtml(person.name)}</span>
              </label>
              `;
            }).join('')}
          </div>
        `}
      </div>
    `;
    
    const modal = showModal(title, body, (displayError) => {
      // Collect selected person IDs
      const selectedPersonIds = Array.from(document.querySelectorAll('.heirgapr-person-checkbox:checked'))
        .map(cb => parseInt(cb.value));
      
      // Save to backend
      ajax('heirgapr_update_collection_people', {
        collection_id: collectionId,
        person_ids: selectedPersonIds
      })
      .then(data => {
        if (handleAjaxError(data)) {
          displayError(data.data?.message || 'Failed to save');
          return false;
        }
        
        showToast(heirgaprDashboard.i18n.saved || 'People saved successfully', 'success');
        
        // Call the onClose callback with updated count
        if (typeof onClose === 'function') {
          onClose(selectedPersonIds.length);
        }
        
        return true; // Close modal
      })
      .catch(err => {
        displayError('Error saving');
        return false;
      });
    }, 'Save', 'Cancel', 'btn-primary');
  }
  
  /**
   * Approve access request - with role selection
   */
  window.approveAccessRequest = function(requestId, checkbox) {
    // Create modal for role selection using standard modal structure
    const roleModal = ModalSystem.create({
      type: 'custom',
      html: `
        <div class="modal-wrapper">
          <div class="modal-dialog">
            <div class="modal-content">
              <div class="modal-header">
                <span class="modal-title">Select Role for New User</span>
                <button type="button" class="btn-close heirgapr-role-close" aria-label="Close">&times;</button>
              </div>
              <div class="modal-body">
                <p style="margin: 0 0 0.75rem 0; color: #666; font-size: 0.9rem;">Choose the permission level:</p>
                
                <div class="role-options" style="display: flex; flex-direction: column; gap: 0.5rem;">
                  <label style="display: flex; align-items: flex-start; padding: 0.5rem; border: 2px solid #e9ecef; border-radius: 0.25rem; cursor: pointer; transition: all 0.2s;">
                    <input type="radio" name="heirgapr-role" value="standard" checked style="margin-right: 0.5rem; margin-top: 0.2rem; cursor: pointer; flex-shrink: 0;">
                    <div style="flex: 1; line-height: 1.3;">
                      <strong style="display: block; font-size: 0.9rem; margin: 0;">Standard User</strong>
                      <small style="color: #999; font-size: 0.8rem; margin: 0; display: block;">View, like, comment, share</small>
                    </div>
                  </label>
                  
                  <label style="display: flex; align-items: flex-start; padding: 0.5rem; border: 2px solid #e9ecef; border-radius: 0.25rem; cursor: pointer; transition: all 0.2s;">
                    <input type="radio" name="heirgapr-role" value="manager" style="margin-right: 0.5rem; margin-top: 0.2rem; cursor: pointer; flex-shrink: 0;">
                    <div style="flex: 1; line-height: 1.3;">
                      <strong style="display: block; font-size: 0.9rem; margin: 0;">Manager</strong>
                      <small style="color: #999; font-size: 0.8rem; margin: 0; display: block;">Upload, edit, manage albums</small>
                    </div>
                  </label>
                  
                  <label style="display: flex; align-items: flex-start; padding: 0.5rem; border: 2px solid #e9ecef; border-radius: 0.25rem; cursor: pointer; transition: all 0.2s;">
                    <input type="radio" name="heirgapr-role" value="admin" style="margin-right: 0.5rem; margin-top: 0.2rem; cursor: pointer; flex-shrink: 0;">
                    <div style="flex: 1; line-height: 1.3;">
                      <strong style="display: block; font-size: 0.9rem; margin: 0;">Admin</strong>
                      <small style="color: #999; font-size: 0.8rem; margin: 0; display: block;">Full access to all features</small>
                    </div>
                  </label>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary heirgapr-role-cancel">Cancel</button>
                <button type="button" class="btn btn-primary heirgapr-role-confirm">Approve</button>
              </div>
            </div>
          </div>
        </div>
      `,
      buttonHandlers: {
        '.heirgapr-role-close': (closeModal) => {
          closeModal();
        },
        '.heirgapr-role-cancel': (closeModal) => {
          closeModal();
        },
        '.heirgapr-role-confirm': (closeModal) => {
          const selectedRole = document.querySelector('input[name="heirgapr-role"]:checked')?.value;
          
          if (!selectedRole) {
            showToast(heirgaprDashboard.i18n.selectRole, 'error');
            return;
          }
          
          closeModal();
          
          // Send approval with selected role
          ajax('heirgapr_approve_access_request', { request_id: requestId, role: selectedRole })
          .then(data => {
            if (handleAjaxError(data)) return;
            if (data.success) {
              showToast(heirgaprDashboard.i18n.accessApproved, 'success');
              // Remove the request row from table
              const requestRow = document.querySelector(`tr[data-request-id="${requestId}"]`);
              if (requestRow) {
                requestRow.remove();
                
                // Check if there are any more request rows left
                const remainingRows = document.querySelectorAll('.heirgapr-access-request-row');
                if (remainingRows.length === 0) {
                  // No more requests, show empty state
                  const accessRequestsContainer = document.getElementById('heirgapr-access-requests-container');
                  if (accessRequestsContainer) {
                    accessRequestsContainer.innerHTML = '<p class="heirgapr-access-requests-empty">No pending access requests</p>';
                  }
                }
              }
              // Add new user row to users table
              if (data.data && data.data.user) {
                // Reload users table to add new user
                if (typeof window.heirgaprLoadUsersData === 'function') {
                  window.heirgaprLoadUsersData();
                }
              }
            } else {
              showToast('Error: ' + (data.data?.message || 'Failed to approve'), 'error');
            }
          })
        }
      }
    });
    
    // Add backdrop click handler (only close if clicking directly on backdrop, not modal content)
    setTimeout(() => {
      const backdrop = roleModal.querySelector('.modal-wrapper');
      const modalDialog = roleModal.querySelector('.modal-dialog');
      
      if (backdrop) {
        backdrop.addEventListener('click', (e) => {
          // Only close if clicking on the backdrop itself, not on the dialog
          if (e.target === backdrop) {
            const closeBtn = roleModal.querySelector('.heirgapr-role-close');
            closeBtn?.click();
          }
        });
      }
      
      // Prevent clicks on modal-dialog from bubbling to backdrop
      if (modalDialog) {
        modalDialog.addEventListener('click', (e) => {
          e.stopPropagation();
        });
      }
    }, 50);
    
    // Add escape key support
    const handleEscapeKey = (e) => {
      if (e.key === 'Escape' && roleModal && roleModal.style.display !== 'none') {
        const closeBtn = roleModal.querySelector('.heirgapr-role-close');
        closeBtn?.click();
      }
    };
    document.addEventListener('keydown', handleEscapeKey);
    
    // Add hover effect to radio button labels
    setTimeout(() => {
      const labels = document.querySelectorAll('.role-options label');
      labels.forEach(label => {
        label.addEventListener('mouseenter', () => {
          label.style.borderColor = '#0d6efd';
          label.style.backgroundColor = '#f0f7ff';
        });
        label.addEventListener('mouseleave', () => {
          label.style.borderColor = '#e9ecef';
          label.style.backgroundColor = 'transparent';
        });
      });
    }, 50);
  };
  
  /**
   * Deny access request
   */
  window.denyAccessRequest = function(requestId) {
    ajax('heirgapr_deny_access_request', { request_id: requestId })
    .then(data => {
      if (handleAjaxError(data)) return;
      if (data.success) {
        showToast(heirgaprDashboard.i18n.accessDenied, 'success');
        loadAccessRequests();
      } else {
        showToast('Error: ' + (data.data?.message || 'Failed to deny'), 'error');
      }
    })
    .catch(() => showToast('Network error', 'error'));
  };
  
  /**
   * Toggle access request details row
   */
  window.toggleAccessRequestDetails = function(expandId) {
    const el = document.getElementById(expandId);
    if (el) {
      el.classList.toggle('active');
    }
  };
  
  // ========================================
  // MODAL HELPERS (Shared with gallery.js)
  // ========================================
  
  /**
   * Show modal dialog box
   */
  function showModal(title, body, onConfirm, confirmBtnText = 'OK', cancelBtnText = 'Cancel', confirmButtonClass = 'btn-danger') {
    // Use showConfirmModal from gallery.js if available
    if (typeof window.showConfirmModal !== 'undefined') {
      return window.showConfirmModal(title, body, onConfirm, confirmBtnText, cancelBtnText, confirmButtonClass);
    }
    return null;
  }
  
  /**
   * Show rename modal
   */
  function showRenameModal(title, prompt, currentValue, onSubmit) {
    const maxLen = window.heirgapr_MAX_NAME_LENGTH || 32;
    
    ModalSystem.create({
      type: 'input',
      title: title || 'Rename',
      message: prompt || 'Enter new name:',
      inputValue: currentValue,
      inputPlaceholder: 'New name...',
      confirmLabel: 'Rename',
      cancelLabel: 'Cancel',
      callbacks: {
        onConfirm: (value) => {
          if (!value || !value.trim()) {
            heirgaprToast.show('Name cannot be empty', 'error');
            return false;
          }
          
          if (value.length > maxLen) {
            heirgaprToast.show(`Name cannot exceed ${maxLen} characters`, 'error');
            return false;
          }
          
          onSubmit(value.trim());
        },
        onCancel: () => {
          // User cancelled
        }
      }
    });
    
    // Auto-focus input after a brief delay
    setTimeout(() => {
      const input = document.querySelector('.heirgapr-modal-input');
      if (input) {
        input.focus();
        input.select();
      }
    }, 50);
  }
  
  /**
   * Show avatar selection dialog with gallery picker
   */
  function showAvatarDialog(personId, displayName, firstName, lastName, currentAvatarUrl, currentColorIndex, onSelect) {
    const body = `
      <div class="heirgapr-avatar-dialog-wrapper">
        <!-- Left: Current Avatar -->
        <div class="heirgapr-avatar-dialog-left">
          <p class="heirgapr-avatar-dialog-title">Current Avatar</p>
          <div id="heirgapr-avatar-current-display" class="heirgapr-avatar-current-display">
            <!-- Will be populated by JS -->
          </div>
        </div>
        
        <!-- Right: Gallery Picker -->
        <div class="heirgapr-avatar-dialog-right">
          <p class="heirgapr-avatar-dialog-title">Choose New Avatar</p>
          
          <!-- Controls: Sort & Size -->
          <div class="heirgapr-avatar-controls">
            <div class="heirgapr-avatar-controls-group">
              <label class="heirgapr-avatar-controls-label">Sort</label>
              <select id="heirgapr-avatar-sort" class="heirgapr-avatar-sort-select">
                <option value="newest">Newest</option>
                <option value="oldest">Oldest</option>
                <option value="year-desc">Year (Newest)</option>
                <option value="year-asc">Year (Oldest)</option>
              </select>
            </div>
            <div class="heirgapr-avatar-controls-group">
              <label class="heirgapr-avatar-controls-label">Size</label>
              <div class="heirgapr-avatar-size-buttons">
                <button class="heirgapr-avatar-size-btn" data-size="6">S</button>
                <button class="heirgapr-avatar-size-btn" data-size="4">M</button>
                <button class="heirgapr-avatar-size-btn heirgapr-avatar-size-active" data-size="3">L</button>
              </div>
            </div>
          </div>
          
          <!-- Filters -->
          <div class="heirgapr-avatar-filters">
            <button id="heirgapr-avatar-gallery-all" class="heirgapr-gallery-filter-btn active" data-filter="all">All Images</button>
            <button id="heirgapr-avatar-gallery-tagged" class="heirgapr-gallery-filter-btn" data-filter="tagged">Tagged</button>
          </div>
          
          <!-- Gallery Grid -->
          <div id="heirgapr-avatar-gallery-grid" class="heirgapr-avatar-gallery-grid">
            <p style="grid-column:1/-1;text-align:center;color:#999;padding:20px;font-size:13px;">Loading images...</p>
          </div>
          
          <!-- Load More -->
          <button id="heirgapr-avatar-load-more" class="heirgapr-avatar-load-more" style="display:none;">Load More</button>
        </div>
      </div>
    `;
    
    // Create custom modal with only a Return button
    const avatarModal = ModalSystem.create({
      type: 'custom',
      html: `
        <div class="modal-wrapper">
          <div class="modal-dialog" style="max-width: 800px;">
            <div class="modal-content">
              <div class="modal-header">
                <h5 class="modal-title">Select Avatar: ${displayName}</h5>
                <button type="button" class="modal-close heirgapr-avatar-close" aria-label="Close">&times;</button>
              </div>
              <div class="modal-body">
                ${body}
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-secondary heirgapr-avatar-return">Return</button>
              </div>
            </div>
          </div>
        </div>
      `,
      buttonHandlers: {
        '.heirgapr-avatar-close': (closeModal) => closeModal(),
        '.heirgapr-avatar-return': (closeModal) => closeModal()
      }
    });
    
    let currentFilter = 'all';
    let currentSort = 'newest';
    let currentSize = '3';
    let currentPage = 1;
    
    setTimeout(() => {
      // Find the actual modal wrapper (it's the most recently added one)
      const modalWrappers = document.querySelectorAll('.modal-wrapper');
      const wrapper = modalWrappers[modalWrappers.length - 1];
      
      // Setup backdrop click to close modal
      if (wrapper) {
        wrapper.addEventListener('click', (e) => {
          // Close if clicking on the wrapper (backdrop area), not on modal-content
          if (e.target === wrapper) {
            const closeBtn = wrapper.querySelector('.heirgapr-avatar-close');
            if (closeBtn) closeBtn.click();
          }
        });
      }
      
      const currentDisplay = document.getElementById('heirgapr-avatar-current-display');
      const galleryAllBtn = document.getElementById('heirgapr-avatar-gallery-all');
      const galleryTaggedBtn = document.getElementById('heirgapr-avatar-gallery-tagged');
      const galleryGrid = document.getElementById('heirgapr-avatar-gallery-grid');
      const sortSelect = document.getElementById('heirgapr-avatar-sort');
      const sizeButtons = document.querySelectorAll('.heirgapr-avatar-size-btn');
      const loadMoreBtn = document.getElementById('heirgapr-avatar-load-more');
      
      // Add reset button to modal footer
      // Find the most recently created modal (the avatar dialog)
      const allModals = document.querySelectorAll('.modal-wrapper');
      const currentModal = allModals[allModals.length - 1];
      const modalFooter = currentModal?.querySelector('.modal-footer');
      if (modalFooter) {
        const resetBtn = document.createElement('button');
        resetBtn.id = 'heirgapr-avatar-reset-btn';
        resetBtn.type = 'button';
        resetBtn.className = 'btn btn-outline-secondary';
        resetBtn.textContent = '↺ Reset to Default';
        resetBtn.style.marginRight = 'auto';
        modalFooter.insertBefore(resetBtn, modalFooter.firstChild);
        
        resetBtn.addEventListener('click', () => {
          ajax('heirgapr_set_person_avatar', { person_id: personId, avatar_image_id: 0 })
          .then(data => {
            if (handleAjaxError(data)) return;
            if (data.success) {
              // Update all avatar elements for this person (in people list and albums section)
              const personAvatarEls = document.querySelectorAll(`.heirgapr-person-avatar[data-person-id="${personId}"]`);
              personAvatarEls.forEach(personAvatarEl => {
                const initials = getPersonInitials(firstName, lastName, displayName);
                const colorIndex = getConsistentAvatarColorIndex(personId);
                const singleClass = initials.length === 1 ? 'heirgapr-avatar-placeholder--single-initial' : '';
                personAvatarEl.innerHTML = `<div class="heirgapr-avatar-placeholder ${singleClass} heirgapr-avatar-color-${colorIndex}">${initials}</div>`;
              });
              
              closeAvatarDialog();
              onSelect(null);
      showToast(heirgaprDashboard.i18n.avatarResetToDefault, {type: 'success'});
            } else {
              showToast(heirgaprDashboard.i18n.failedToResetAvatar, {type: 'error'});
            }
          })
          .catch(err => {

            showToast('Error resetting avatar', {type: 'error'});
          });
        });
      }
      
      // Display current avatar
      if (currentAvatarUrl) {
        currentDisplay.innerHTML = `<img src="${currentAvatarUrl}" alt="Current Avatar" style="width:100%;height:100%;object-fit:cover;display:block;" />`;
      } else {
        const initials = getPersonInitials(firstName, lastName, displayName);
        currentDisplay.className = 'heirgapr-avatar-placeholder--large heirgapr-avatar-color-' + currentColorIndex + (initials.length === 1 ? ' heirgapr-avatar-placeholder--single-initial' : ' heirgapr-avatar-placeholder--double-initial');
        currentDisplay.innerHTML = initials;
        currentDisplay.style.fontSize = initials.length === 1 ? '40px' : '20px';
        currentDisplay.style.color = 'white';
        currentDisplay.style.display = 'flex';
        currentDisplay.style.alignItems = 'center';
        currentDisplay.style.justifyContent = 'center';
        currentDisplay.style.width = '100px';
        currentDisplay.style.height = '100px';
      }
      
      // Sort change
      sortSelect.addEventListener('change', (e) => {
        currentSort = e.target.value;
        currentPage = 1;
        galleryGrid.innerHTML = '';
        loadAvatarGallery(personId, currentFilter, currentSort, currentPage, galleryGrid, personId, displayName, firstName, lastName, onSelect, loadMoreBtn, currentSize);
      });
      
      // Size buttons - adjust gap based on size
      sizeButtons.forEach(btn => {
        btn.addEventListener('click', () => {
          sizeButtons.forEach(b => b.classList.remove('heirgapr-avatar-size-active'));
          btn.classList.add('heirgapr-avatar-size-active');
          
          currentSize = btn.getAttribute('data-size');
          galleryGrid.style.setProperty('--grid-columns', currentSize);
        });
      });
      
      // Gallery filter buttons
      galleryAllBtn.addEventListener('click', () => {
        currentFilter = 'all';
        currentPage = 1;
        galleryAllBtn.classList.add('active');
        galleryTaggedBtn.classList.remove('active');
        galleryGrid.innerHTML = '';
        loadAvatarGallery(personId, currentFilter, currentSort, currentPage, galleryGrid, personId, displayName, firstName, lastName, onSelect, loadMoreBtn, currentSize);
      });
      
      galleryTaggedBtn.addEventListener('click', () => {
        currentFilter = 'tagged';
        currentPage = 1;
        galleryTaggedBtn.classList.add('active');
        galleryAllBtn.classList.remove('active');
        galleryGrid.innerHTML = '';
        loadAvatarGallery(personId, currentFilter, currentSort, currentPage, galleryGrid, personId, displayName, firstName, lastName, onSelect, loadMoreBtn, currentSize);
      });
      
      // Load more button
      loadMoreBtn.addEventListener('click', () => {
        currentPage += 1;
        loadAvatarGallery(personId, currentFilter, currentSort, currentPage, galleryGrid, personId, displayName, firstName, lastName, onSelect, loadMoreBtn, currentSize, true);
      });
      
      // Load gallery initially
      currentPage = 1;
      // Set initial grid size
      galleryGrid.style.setProperty('--grid-columns', currentSize);
      loadAvatarGallery(personId, currentFilter, currentSort, currentPage, galleryGrid, personId, displayName, firstName, lastName, onSelect, loadMoreBtn, currentSize);
    }, 50);
  }
  
  function loadAvatarGallery(personId, filter, sort, page, gridElement, personTermId, displayName, firstName, lastName, onSelect, loadMoreBtn, size = '4', isLoadMore = false) {
    const action = filter === 'all' ? 'heirgapr_get_all_images' : 'heirgapr_get_person_tagged_images';
    
    // Show loading state on button
    if (loadMoreBtn && isLoadMore) {
      loadMoreBtn.disabled = true;
      loadMoreBtn.textContent = 'Loading...';
      loadMoreBtn.style.opacity = '0.6';
    }
    
    const data_params = {
      page: page,
      sort: sort,
    };
    
    if (filter === 'tagged') {
      data_params.person_id = personTermId;
    }
    
    ajax(action, data_params)
    .then(data => {
      if (handleAjaxError(data)) {
        if (!isLoadMore) gridElement.innerHTML = '<p style="grid-column:1/-1;text-align:center;color:#999;padding:20px;">Error loading images</p>';
        if (loadMoreBtn) loadMoreBtn.style.display = 'none';
        return;
      }
      if (!data.success) {
        const msg = filter === 'tagged' ? 'No images tagged with this person' : 'No images found';
        if (!isLoadMore) {
          gridElement.innerHTML = `<p style="grid-column:1/-1;text-align:center;color:#999;padding:20px;">${msg}</p>`;
        }
        if (loadMoreBtn) loadMoreBtn.style.display = 'none';
        return;
      }
      
      const images = data.data.images || [];
      const hasMore = data.data.has_more;
      
      if (images.length === 0) {
        const msg = filter === 'tagged' ? 'No images tagged with this person' : 'No images found';
        if (!isLoadMore) {
          gridElement.innerHTML = `<p style="grid-column:1/-1;text-align:center;color:#999;padding:20px;">${msg}</p>`;
        }
        loadMoreBtn.style.display = 'none';
        return;
      }
      
      if (!isLoadMore) {
        // First load - replace all
        renderAvatarGallery(images, gridElement, personTermId, onSelect);
      } else {
        // Append to existing
        appendAvatarGallery(images, gridElement, personTermId, onSelect);
        // Scroll down slightly to indicate new content loaded
        setTimeout(() => {
          gridElement.scrollTop += 30;
        }, 100);
      }
      
      loadMoreBtn.style.display = hasMore ? 'block' : 'none';
      // Restore button state
      if (loadMoreBtn && isLoadMore) {
        loadMoreBtn.disabled = false;
        loadMoreBtn.textContent = 'Load More';
        loadMoreBtn.style.opacity = '1';
      }
    })
    .catch(err => {

      if (!isLoadMore) {
        gridElement.innerHTML = '<p style="grid-column:1/-1;text-align:center;color:#999;padding:20px;">Error loading images</p>';
      }
      loadMoreBtn.style.display = 'none';
      // Restore button state on error
      if (loadMoreBtn && isLoadMore) {
        loadMoreBtn.disabled = false;
        loadMoreBtn.textContent = 'Load More';
        loadMoreBtn.style.opacity = '1';
      }
    });
  }
  
  function renderAvatarGallery(images, gridElement, personTermId, onSelect) {
    gridElement.innerHTML = images.map(img => `
      <div class="heirgapr-avatar-choice" data-image-id="${img.id}">
        <img src="${img.thumb}" alt="Avatar option" />
      </div>
    `).join('');
    
    attachAvatarClickHandlers(gridElement, personTermId, onSelect);
  }
  
  function appendAvatarGallery(images, gridElement, personTermId, onSelect) {
    const html = images.map(img => `
      <div class="heirgapr-avatar-choice" data-image-id="${img.id}">
        <img src="${img.thumb}" alt="Avatar option" />
      </div>
    `).join('');
    
    gridElement.insertAdjacentHTML('beforeend', html);
    
    // Attach handlers to newly added elements
    const newChoices = gridElement.querySelectorAll('.heirgapr-avatar-choice:not([data-handler-attached])');
    newChoices.forEach(el => attachAvatarClickHandler(el, personTermId, onSelect));
  }
  
  function attachAvatarClickHandlers(gridElement, personTermId, onSelect) {
    gridElement.querySelectorAll('.heirgapr-avatar-choice').forEach(el => {
      attachAvatarClickHandler(el, personTermId, onSelect);
    });
  }
  
  function attachAvatarClickHandler(el, personTermId, onSelect) {
    if (el.hasAttribute('data-handler-attached')) return;
    
    el.addEventListener('click', () => {
      const avatarImageId = el.getAttribute('data-image-id');
      ajax('heirgapr_set_person_avatar', { person_id: personTermId, avatar_image_id: avatarImageId })
      .then(data => {
        if (handleAjaxError(data)) return;
        if (data.success) {
          // Get the thumbnail URL from the response
          const avatarUrl = data.data?.thumb_url || '';
          
          // Update current avatar display in dialog (real-time feedback)
          const currentDisplay = document.getElementById('heirgapr-avatar-current-display');
          if (currentDisplay && avatarUrl) {
            currentDisplay.className = 'heirgapr-avatar-current-display';
            currentDisplay.innerHTML = `<img src="${avatarUrl}" alt="Current Avatar" style="width:100%;height:100%;object-fit:cover;display:block;" />`;
          }
          
          // Update all avatar elements for this person (in people list and albums section)
          const personAvatarEls = document.querySelectorAll(`.heirgapr-person-avatar[data-person-id="${personTermId}"]`);
          personAvatarEls.forEach(el => {
            if (avatarUrl) {
              el.innerHTML = `<img src="${avatarUrl}" alt="Avatar" />`;
            }
          });
          
          onSelect(avatarUrl);
          showToast(heirgaprDashboard.i18n.avatarUpdated, {type: 'success'});
        } else {
          showToast('Failed to save avatar', {type: 'error'});
        }
      })
      .catch(err => {

        showToast('Error saving avatar', {type: 'error'});
      });
    });
    
    el.setAttribute('data-handler-attached', 'true');
  }
  
  function closeAvatarDialog() {
    // Find and remove the most recently added modal-wrapper
    const modals = document.querySelectorAll('.modal-wrapper');
    if (modals.length > 0) {
      modals[modals.length - 1].remove();
    }
  }

  // ========================================
  // CUSTOM METADATA MANAGEMENT
  // ========================================

  /**
   * Initialize custom metadata functionality
   * Set up event listeners for tab switching, add field button, etc.
   */
  /**
   * Initialize dashboard custom fields
   * 
   * NOTE: This function has been moved to the custom fields add-on
   * See: heirloom-gallery-custom-fields-addon/assets/js/custom-fields-dashboard.js
   * 
   * Core triggers 'HEIRGAPR_Dashboard_ready' hook, add-on listens and initializes
   */
  // REMOVED - Moved to add-on

  /**
   * Load standard field visibility (CORE functionality - always load)
   */
  function loadStandardFields() {
    ajax('heirgapr_get_standard_fields_visibility', {})
      .then(data => {
        if (handleAjaxError(data)) return;
        
        // Try both data.visibility and data.data.visibility
        const visibility = data.visibility || data.data?.visibility || {};
        const fieldOrder = data.order || data.data?.order || null;
        const fields = data.fields || data.data?.fields || {};
        
        standardFieldsConfig = fields;  // Store for reset callback
        
        // Build a map of defaults from the field config's default_visible property
        defaultFieldVisibility = {};
        Object.keys(fields).forEach(fieldId => {
          if (fields[fieldId]) {
            defaultFieldVisibility[fieldId] = {
              label: fields[fieldId].label || fieldId,
              visible: fields[fieldId].default_visible === true
            };
          }
        });
        
        renderStandardFieldToggles(visibility, fieldOrder, fields);
      })
      .catch(err => {
      });
  }


  /**
   * Load custom metadata fields
   * 
   * NOTE: This function has been moved to the custom fields add-on
   * See: heirloom-gallery-custom-fields-addon/assets/js/custom-fields-dashboard.js
   * 
   * Add-on handles loading and rendering of custom fields when activated
   */
  // REMOVED - Moved to add-on

  /**
   * Render standard field visibility toggles with example values
   */
  function renderStandardFieldToggles(visibility, fieldOrder = null, fields = {}) {
    const container = document.getElementById('heirgapr-standard-fields-toggles');
    if (!container) {
      return;
    }

    // Preserve the section label if it exists
    const existingLabel = container.querySelector('.heirgapr-fields-section-label');
    const labelHTML = existingLabel ? existingLabel.outerHTML : '<div class="heirgapr-fields-section-label">Standard Fields</div>';
    
    container.innerHTML = labelHTML;

    // Create "Reset to Defaults" button and add to header
    const buttonContainer = document.getElementById('heirgapr-reset-button-container');
    if (buttonContainer) {
      buttonContainer.innerHTML = '';
      
      const resetBtn = document.createElement('button');
      resetBtn.className = 'btn btn-secondary btn-sm';
      resetBtn.textContent = 'Reset to Defaults';
      resetBtn.style.fontSize = '0.85rem';
      resetBtn.addEventListener('click', (e) => {
        e.preventDefault();
        
        // Build dynamic confirmation message based on default field visibility
        const willShow = [];
        const willHide = [];
        
        Object.keys(defaultFieldVisibility).forEach(fieldId => {
          const info = defaultFieldVisibility[fieldId];
          const order = (standardFieldsConfig[fieldId]?.order ?? 999);
          
          if (info.visible) {
            willShow.push({ label: info.label, order });
          } else {
            willHide.push({ label: info.label, order });
          }
        });
        
        // Sort by order field instead of alphabetically
        willShow.sort((a, b) => a.order - b.order);
        willHide.sort((a, b) => a.order - b.order);
        
        // Build table rows
        let tableHTML = `
          <table style="width: 100%; margin: 1rem 0; border-collapse: collapse;">
            <tr>
              <td style="width: 50%; padding: 0 12px; vertical-align: top;">
                <div style="font-weight: bold; color: #2d5016; margin-bottom: 8px;">Will Show</div>
                <ul style="margin: 0; padding-left: 20px; font-size: 13px; line-height: 1.6;">
                  ${willShow.map(item => `<li>${escapeHtml(item.label)}</li>`).join('')}
                </ul>
              </td>
              <td style="width: 50%; padding: 0 12px; vertical-align: top; border-left: 1px solid #e0e0e0;">
                <div style="font-weight: bold; color: #d32f2f; margin-bottom: 8px;">Will Hide</div>
              <ul style="margin: 0; padding-left: 20px; font-size: 13px; line-height: 1.6;">
                ${willHide.map(item => `<li>${escapeHtml(item.label)}</li>`).join('')}
              </ul>
            </td>
          </tr>
        </table>
      `;
      
      const footnote = `
        <p style="margin-top: 1.5rem; margin-bottom: 0; font-size: 12px; color: #666; font-style: italic; line-height: 1.5;">
          <strong>Note:</strong> Resetting to defaults will also restore the default field order. No image data will be lost — you can always toggle the standard fields back on or change their order at any time.
        </p>
      `;
      
      const message = `<p style="margin-top: 0;">Reset all field visibility to defaults?</p>${tableHTML}${footnote}`;
      
      showConfirmModal(
        'Reset Field Visibility',
        message,
        () => {
          resetStandardFieldsToDefaults();
        },
        'Reset to Defaults',
        'Cancel',
        'btn-warning'
      );
      });
      
      buttonContainer.appendChild(resetBtn);
    }

    // Example values for each field to help users understand what they contain
    const examples = {
      'title': 'Sunset at the Beach',
      'caption': 'Summer vacation 2024',
      'date': 'June 15, 2024',
      'uploaded_by': 'John Smith',
      'upload_date': 'March 23, 2026',
      'location': 'San Francisco, CA',
      'certainty': 'High confidence',
      'albums': 'Vacations, Family, 2024',
      'people': 'John, Sarah, Emma'
    };

    // Render toggles for each field in the fields object
    // Use visibility as a lookup for each field's current visibility state
    // Sort fields by provided order, or by field config order
    let orderedFields;
    if (fieldOrder && typeof fieldOrder === 'object' && Object.keys(fieldOrder).length > 0) {
      // Sort by provided order values
      orderedFields = Object.entries(fields).sort(([a], [b]) => {
        const orderA = fieldOrder[a] !== undefined ? fieldOrder[a] : 999;
        const orderB = fieldOrder[b] !== undefined ? fieldOrder[b] : 999;
        return orderA - orderB;
      });
    } else {
      // Fallback: Sort by field config's order property
      orderedFields = Object.entries(fields).sort(([a, aConfig], [b, bConfig]) => {
        const orderA = aConfig?.order ?? 999;
        const orderB = bConfig?.order ?? 999;
        return orderA - orderB;
      });
    }
    
    // Track drag state
    let draggedElement = null;

    orderedFields.forEach(([fieldId, fieldConfig]) => {
      // Get visibility state from visibility object (lookup), not from fieldConfig
      const isVisible = visibility[fieldId] !== false;  // Default to true if not explicitly false
      
      // Get label from fields configuration
      const fieldLabel = fieldConfig?.label || fieldId;

      const example = examples[fieldId] || '';

      const wrapper = document.createElement('div');
      wrapper.className = 'heirgapr-standard-field-toggle';
      wrapper.draggable = true;
      wrapper.dataset.fieldId = fieldId;

      // Drag event handlers
      wrapper.addEventListener('dragstart', (e) => {
        draggedElement = wrapper;
        wrapper.classList.add('heirgapr-dragging');
        e.dataTransfer.effectAllowed = 'move';
      });

      wrapper.addEventListener('dragend', (e) => {
        wrapper.classList.remove('heirgapr-dragging');
        draggedElement = null;
      });

      wrapper.addEventListener('dragover', (e) => {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        
        if (draggedElement && draggedElement !== wrapper) {
          wrapper.classList.add('heirgapr-drag-over');
        }
      });

      wrapper.addEventListener('dragleave', (e) => {
        wrapper.classList.remove('heirgapr-drag-over');
      });

      wrapper.addEventListener('drop', (e) => {
        e.preventDefault();
        wrapper.classList.remove('heirgapr-drag-over');
        
        if (draggedElement && draggedElement !== wrapper) {
          // Reorder in DOM
          const allToggles = container.querySelectorAll('[data-field-id]');
          const draggedIndex = Array.from(allToggles).indexOf(draggedElement);
          const targetIndex = Array.from(allToggles).indexOf(wrapper);
          
          if (draggedIndex < targetIndex) {
            wrapper.parentNode.insertBefore(draggedElement, wrapper.nextSibling);
          } else {
            wrapper.parentNode.insertBefore(draggedElement, wrapper);
          }
          
          // Save new order to server
          saveStandardFieldOrder();
        }
      });

      // Create main row container for drag handle + label/type
      const row1 = document.createElement('div');
      row1.className = 'heirgapr-standard-field-row1';

      // Left section: drag handle + checkbox
      const leftSection = document.createElement('div');
      leftSection.className = 'heirgapr-standard-field-left';

      const dragHandle = document.createElement('span');
      dragHandle.className = 'heirgapr-drag-handle';
      dragHandle.textContent = '⋮⋮';
      dragHandle.title = 'Drag to reorder';

      const input = document.createElement('input');
      input.type = 'checkbox';
      input.id = `heirgapr-toggle-${fieldId}`;
      input.checked = isVisible;
      input.dataset.field = fieldId;
      input.addEventListener('change', () => {
        updateStandardFieldVisibility(fieldId, input.checked);
      });

      leftSection.appendChild(dragHandle);
      leftSection.appendChild(input);

      // Content section: label + type (first line only)
      const contentSection = document.createElement('div');
      contentSection.className = 'heirgapr-standard-field-content';

      const labelEl = document.createElement('label');
      labelEl.htmlFor = `heirgapr-toggle-${fieldId}`;
      labelEl.textContent = fieldLabel;
      labelEl.className = 'heirgapr-standard-field-label';

      // Get field type from fields configuration
      const fieldType = fields[fieldId]?.type || 'qwerty';
      
      // Create separator
      const separator = document.createElement('span');
      separator.className = 'heirgapr-field-separator';
      separator.textContent = ' — ';
      
      // Create field type display
      const typeEl = document.createElement('span');
      typeEl.className = 'heirgapr-standard-field-type';
      typeEl.textContent = fieldType;

      contentSection.appendChild(labelEl);
      contentSection.appendChild(separator);
      contentSection.appendChild(typeEl);

      row1.appendChild(leftSection);
      row1.appendChild(contentSection);

      // Description section (second line)
      const description = fields[fieldId]?.description || '';
      if (description) {
        const descriptionSection = document.createElement('div');
        descriptionSection.className = 'heirgapr-standard-field-description';
        descriptionSection.textContent = description;
        wrapper.appendChild(row1);
        wrapper.appendChild(descriptionSection);
      } else {
        wrapper.appendChild(row1);
      }

      container.appendChild(wrapper);
    });
  }

  /**
   * Save reordered standard field positions to server
   */
  function saveStandardFieldOrder() {
    const container = document.getElementById('heirgapr-standard-fields-toggles');
    const toggles = container.querySelectorAll('[data-field-id]');
    
    const newOrder = {};
    toggles.forEach((toggle, index) => {
      const fieldId = toggle.dataset.fieldId;
      newOrder[fieldId] = index;
    });
    

    
    ajax('heirgapr_update_standard_fields_order', {
      order: newOrder
    })
    .then(data => {

      if (handleAjaxError(data)) return;
      showToast(heirgaprDashboard.i18n.fieldOrderSaved, {type: 'success'});
    })
    .catch(err => {

      showToast('Error saving field order', {type: 'error'});
    });
  }

  /**
   * Reset standard fields visibility to defaults
   */
  function resetStandardFieldsToDefaults() {
    ajax('heirgapr_reset_standard_fields_visibility', {})
      .then(data => {
        if (handleAjaxError(data)) return;
        
        // Response structure: {success: true, data: {message: "...", visibility: {...}, defaultFieldInfo: {...}}}
        if (!data.data || !data.data.visibility) {

          showToast('Error: Invalid response from server', {type: 'error'});
          return;
        }
        
        // Update defaultFieldVisibility with server response
        if (data.data.defaultFieldInfo) {
          defaultFieldVisibility = {};
          Object.keys(data.data.defaultFieldInfo).forEach(fieldId => {
            defaultFieldVisibility[fieldId] = data.data.defaultFieldInfo[fieldId];
          });
        }
        
        // When resetting, also reset order to defaults (pass null to use fallback order)
        renderStandardFieldToggles(data.data.visibility, null, standardFieldsConfig);
      showToast(heirgaprDashboard.i18n.fieldOrderResetToDefaults, {type: 'success'});
      })
      .catch(err => {

        showToast('Error resetting to defaults', {type: 'error'});
      });
  }

  /**
   * Update standard field visibility
   */
  function updateStandardFieldVisibility(field, visible) {
    ajax('heirgapr_update_standard_fields_visibility', {
      field: field,
      visible: visible ? 1 : 0
    })
    .then(data => {
      if (handleAjaxError(data)) return;
      showToast(`${field} field ${visible ? 'shown' : 'hidden'}`, {type: 'success'});
    })
    .catch(err => {

      showToast('Error updating field visibility', {type: 'error'});
    });
  }

  /**
   * Render custom metadata fields split by position (above/below)
   */
  /**
   * Custom Field UI Functions (Removed - Moved to Add-on)
   * 
   * The following functions have been moved to the custom fields add-on:
   * - renderCustomMetadataFields()
   * - enableFieldReordering()
   * - createFieldItemElement()
   * - getDragAfterElement()
   * - saveFieldOrder()
   * - generateSlug()
   * - duplicateCustomField()
   * - showCustomFieldModal()
   * - attachFieldFormHandlers()
   * - addDropdownOption()
   * - checkTypeChangeWarning()
   * - createCustomField()
   * - updateCustomField()
   * - deleteCustomField()
   * - confirmDeleteField()
   * - unescapeValue()
   * - escapeHtmlAttribute()
   * - escapeHtml() (custom field version)
   * 
   * Location: heirloom-gallery-custom-fields-addon/assets/js/custom-fields-dashboard.js
   * 
   * Core dashboard.js now:
   * 1. Loads standard fields directly via loadStandardFields()
   * 2. Triggers 'HEIRGAPR_Dashboard_ready' hook for add-ons to initialize
   * 3. Add-on listens and sets up custom field UI
   */
  
  // REMOVED BLOCK - Moved to add-on
  // Original functions: renderCustomMetadataFields through deleteCustomField
  // See heirloom-gallery-custom-fields-addon/assets/js/custom-fields-dashboard.js

  // Placeholder to maintain any references that might call these functions
  function renderCustomMetadataFields(fields) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.renderCustomMetadataFields()
    console.warn('[Heirloom Gallery] renderCustomMetadataFields moved to add-on');
  }

  /**
   * Enable drag-and-drop reordering for field lists (REMOVED - Moved to Add-on)
   */
  function enableFieldReordering() {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.enableFieldReordering()
  }

  /**
   * Unescape common escaped characters in field values (REMOVED - Moved to Add-on)
   */
  function unescapeValue(str) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.unescapeValue()
    if (!str) return str;
    return String(str)
      .replace(/\\'/g, "'")
      .replace(/\\"/g, '"')
      .replace(/\\\\/g, '\\');
  }

  /**
   * Escape HTML special characters for use in HTML attributes (REMOVED - Moved to Add-on)
   */
  function escapeHtmlAttribute(str) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.escapeHtmlAttribute()
    if (!str) return str;
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  /**
   * Create a field item element with action buttons (REMOVED - Moved to Add-on)
   */
  function createFieldItemElement(field) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.createFieldItemElement()
    return document.createElement('div');
  }

  /**
   * Find the element after which to insert the dragged element (REMOVED - Moved to Add-on)
   */
  function getDragAfterElement(container) {
    // MOVED TO ADD-ON
    return null;
  }

  /**
   * Save field order after drag-and-drop (REMOVED - Moved to Add-on)
   */
  function saveFieldOrder() {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.saveFieldOrder()
  }

  /**
   * Generate URL-safe slug from name (REMOVED - Moved to Add-on)
   */
  function generateSlug(name) {
    // MOVED TO ADD-ON
    return '';
  }

  /**
   * Duplicate a custom field (REMOVED - Moved to Add-on)
   */
  function duplicateCustomField(fieldId) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.duplicateCustomField()
  }

  /**
   * Show modal for creating or editing a custom field (REMOVED - Moved to Add-on)
   */
  function showCustomFieldModal(field = null, isDuplicate = false) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.showCustomFieldModal()
  }

  /**
   * Attach event handlers to field form (REMOVED - Moved to Add-on)
   */
  function attachFieldFormHandlers(field, isDuplicate = false, isLocked = false) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.attachFieldFormHandlers()
  }

  /**
   * Add dropdown option input (REMOVED - Moved to Add-on)
   */
  function addDropdownOption(value = '', isDefault = false, optionId = null) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.addDropdownOption()
  }

  /**
   * Check if type change has data and show warning (REMOVED - Moved to Add-on)
   */
  function checkTypeChangeWarning(fieldId, newType) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.checkTypeChangeWarning()
  }

  /**
   * Create a new custom field (REMOVED - Moved to Add-on)
   */
  function createCustomField(form, origField = null) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.createCustomField()
  }

  /**
   * Update a custom field (REMOVED - Moved to Add-on)
   */
  function updateCustomField(form, fieldId, confirmTypeChange, isSlugUnlocked = false) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.updateCustomField()
  }

  /**
   * Confirm delete field (REMOVED - Moved to Add-on)
   */
  function confirmDeleteField(field) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.confirmDeleteField()
  }

  /**
   * Delete a custom field (REMOVED - Moved to Add-on)
   */
  function deleteCustomField(fieldId, purgeData) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.deleteCustomField()
  }

  /**
   * Reorder fields based on drag and drop (REMOVED - Moved to Add-on)
   */
  function reorderFields(draggedId, targetId) {
    // MOVED TO ADD-ON
  }

  /**
   * Generate URL-safe slug from name (REMOVED - Moved to Add-on)
   */
  function generateSlug(name) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.generateSlug()
    return '';
  }

  /**
   * Duplicate a custom field (REMOVED - Moved to Add-on)
   */
  function duplicateCustomField(fieldId) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.duplicateCustomField()
  }

  /**
   * Show modal for creating or editing a custom field (REMOVED - Moved to Add-on)
   */
  function showCustomFieldModal(field = null, isDuplicate = false) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.showCustomFieldModal()
  }

  /**
   * Attach event handlers to field form (REMOVED - Moved to Add-on)
   */
  function attachFieldFormHandlers(field, isDuplicate = false, isLocked = false) {
    // MOVED TO ADD-ON - This is now handled by CustomFieldsDashboard.attachFieldFormHandlers()
  }

  /**
   * Reorder fields based on drag and drop (REMOVED - Moved to Add-on)

    // Show/hide dropdown options manager and option default buttons based on type
    typeSelect.addEventListener('change', () => {
      const isDropdown = typeSelect.value === 'dropdown';
      const dropdownOptionButtons = dropdownManager.querySelectorAll('.heirgapr-option-default-btn');
      
      if (isDropdown) {
        // ALWAYS show dropdown options when type is dropdown, regardless of other toggles
        dropdownGroup.style.display = 'block';
        // Hide default value text input
        if (defaultValueGroup) defaultValueGroup.style.display = 'none';
        // Show/hide star buttons based on enable-default checkbox state
        dropdownOptionButtons.forEach(btn => btn.style.display = enableDefaultCheckbox?.checked ? 'flex' : 'none');
        
        if (dropdownManager.children.length === 0) {
          // Auto-create first option with default name for better UX
          addDropdownOption('Option 1', false);
        }
      } else {
        // Hide dropdown options and star buttons when NOT dropdown
        dropdownGroup.style.display = 'none';
        dropdownOptionButtons.forEach(btn => btn.style.display = 'none');
        // Show/hide default value text input based on enable-default checkbox state
        if (defaultValueGroup) {
          defaultValueGroup.style.display = enableDefaultCheckbox?.checked ? 'block' : 'none';
        }
      }

      // Check if type is changing and field has data (only for editing, not duplicating)
      if (!isDuplicate && field && field.type !== typeSelect.value) {
        checkTypeChangeWarning(field.id, typeSelect.value);
      } else {
        typeWarning.style.display = 'none';
        // Reset type change confirmation when type reverts to original
        form.dataset.typeChangeConfirmed = '0';
      }
    });

    // Add dropdown option button
    document.getElementById('heirgapr-add-option-btn').addEventListener('click', () => addDropdownOption());

    // Form submission
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      
      const formError = document.getElementById('heirgapr-form-error');
      const errorMessage = document.getElementById('heirgapr-error-message');
      
      // Check if type is being changed and requires confirmation
      const typeChanged = field && field.type !== typeSelect.value;
      if (typeChanged && field) {
        const typeChangeConfirmed = form.dataset.typeChangeConfirmed === '1';
        
        // Type is being changed but not confirmed yet - need modal first
        if (!typeChangeConfirmed && !isDuplicate) {

          checkTypeChangeWarning(field.id, typeSelect.value);
          return;
        }
        
        // If type change is confirmed via modal but requires special handling, allow it
        if (typeChangeConfirmed && !isDuplicate) {

        }
      }

      // Validate field edit restrictions (when slug_lock=1)
      // NOTE: We use a permissive + transparent model:
      // - Locked fields CAN be edited (type, position, options)
      // - Preview modals WARN about consequences (data loss, etc)
      // - No hard tech restrictions, only data warnings
      if (isLocked && field) {
        // Position CAN be changed - it's a UI-only setting that doesn't affect stored data
        // Type changes are handled by preview modal
      }

      if (typeSelect.value === 'dropdown') {
        const options = Array.from(dropdownManager.querySelectorAll('.heirgapr-dropdown-option input'))
          .map(input => input.value.trim())
          .filter(val => val.length > 0);


        if (options.length === 0) {

          errorMessage.textContent = 'At least one option is required for dropdown fields.';
          formError.style.display = 'block';
          formError.scrollIntoView({ behavior: 'smooth', block: 'center' });
          return;
        }
      }
      
      // Clear any previous errors on successful validation
      formError.style.display = 'none';

      if (isDuplicate && field) {

        createCustomField(form, field);
      } else if (field) {

        // Pass whether type change was confirmed (via modal flag)
        const typeChangeConfirmed = form.dataset.typeChangeConfirmed === '1';
        updateCustomField(form, field.id, typeChangeConfirmed, !isLocked);
      } else {

        createCustomField(form);
      }
    });

    // Trigger initial type selection logic to show/hide appropriate fields
    typeSelect.dispatchEvent(new Event('change'));
    
    // Also initialize hint visibility on load
    hintGroup.style.display = enableHintCheckbox?.checked ? 'block' : 'none';
    
    // Initialize default value visibility for non-dropdowns
    const isDropdown = typeSelect.value === 'dropdown';
    if (!isDropdown) {
      if (defaultValueGroup) {
        defaultValueGroup.style.display = enableDefaultCheckbox?.checked ? 'block' : 'none';
      }
    }

    // Populate dropdown options if editing
    if (field?.type === 'dropdown' && field.dropdown_options) {
      dropdownManager.innerHTML = '';




      
      // Store initial order for comparison on save
      const initialOptionIds = [];
      
      field.dropdown_options.forEach((option, optionIndex) => {
        // Handle both old format (string) and new format (object with id and label)
        const label = (typeof option === 'string') ? option : option.label;
        const optionId = (typeof option === 'object' && option.id) ? option.id : null;
        // Compare option ID to default_value (both should be strings)
        const isDefault = optionId !== null && String(optionId) === String(field.default_value);

        addDropdownOption(label, isDefault, optionId);
        
        // Track the initial order by ID
        if (optionId) {
          initialOptionIds.push(optionId);

        } else {

        }
      });
      
      // Store in a data attribute on the form so we can compare on save
      form.dataset.initialOptionIds = JSON.stringify(initialOptionIds);

      
      // After populating options, ensure star button visibility matches enable-default checkbox state
      const dropdownOptionButtons = dropdownManager.querySelectorAll('.heirgapr-option-default-btn');
      dropdownOptionButtons.forEach(btn => {
        btn.style.display = enableDefaultCheckbox?.checked ? 'flex' : 'none';
      });
      
      // NEW: For locked fields with data, add preview warnings to destructive operations
      // but allow the operations to proceed with user confirmation
      if (field.slug_lock) {
        const deleteButtons = dropdownManager.querySelectorAll('.heirgapr-option-delete-btn');
        
        deleteButtons.forEach((btn, index) => {
          // Remove existing listeners by cloning and replacing to prevent duplicates
          const newBtn = btn.cloneNode(true);
          btn.parentNode.replaceChild(newBtn, btn);
          
          newBtn.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            
            // Get the option ID from the wrapper
            const wrapper = newBtn.closest('.heirgapr-dropdown-option');
            const optionId = wrapper?.dataset?.optionId;
            const optionLabel = wrapper?.querySelector('input[type="text"]')?.value || 'Option ' + (index + 1);
            
            if (!optionId) {
              // No option ID - this is likely a new option not yet saved, safe to delete
              const optionWrapper = newBtn.closest('.heirgapr-dropdown-option');
              if (optionWrapper) optionWrapper.remove();
              return;
            }
            

            
            // Show preview modal for this option's usage
            showOptionDeletePreview(field.id, optionId, optionLabel, (confirmed) => {
              if (confirmed) {
                // User confirmed deletion - remove the option element
                // Backend will handle postmeta cleanup when field is saved
                const optionWrapper = newBtn.closest('.heirgapr-dropdown-option');
                if (optionWrapper) optionWrapper.remove();

              }
            });
          });
        });
      }
    }
    
    // Store original type and check type-change permissions
    if (field && field.slug_lock) {
      typeSelect.dataset.originalType = field.type;
      typeSelect.dataset.dataLocked = '1';
      
      // Type can now be changed for ALL field types - preview modal handles transparency
      // No restrictions - just store original value for preview comparison
    
      // Position can now be changed
      if (positionSelect) {
        positionSelect.dataset.originalPosition = field.position;
        // Position selector is now ENABLED (removed restriction)
      }
      
      // Name input - name can be changed
      if (nameInput) {
        nameInput.title = 'Field name can be edited';
      }
    }
  }

  /**
   * Add a dropdown option input field with default marker button
   */
  function addDropdownOption(value = '', isDefault = false, optionId = null) {
    const manager = document.getElementById('heirgapr-dropdown-options-manager');
    const wrapper = document.createElement('div');
    wrapper.className = 'heirgapr-dropdown-option';
    wrapper.draggable = true;  // Enable dragging
    
    // Store option ID for reordering (if editing existing field)
    if (optionId) {
      wrapper.dataset.optionId = optionId;

    } else {

    }
    
    // Add drag handle icon
    const dragHandle = document.createElement('span');
    dragHandle.className = 'heirgapr-drag-handle';
    dragHandle.innerHTML = '⋮⋮';
    dragHandle.title = 'Drag to reorder options';

    const input = document.createElement('input');
    input.type = 'text';
    input.placeholder = 'Option value';
    input.value = (typeof value === 'string') ? value : '';
    input.maxLength = 100;

    const defaultBtn = document.createElement('button');
    defaultBtn.type = 'button';
    defaultBtn.className = 'heirgapr-option-default-btn';
    defaultBtn.innerHTML = '★';
    defaultBtn.title = 'Mark as default option';
    if (isDefault) {
      defaultBtn.classList.add('active');
    }
    defaultBtn.addEventListener('click', (e) => {
      e.preventDefault();
      const isCurrentlyActive = defaultBtn.classList.contains('active');
      
      if (isCurrentlyActive) {
        // If clicking an active button, deselect it
        defaultBtn.classList.remove('active');
      } else {
        // If clicking an inactive button, remove active from all and activate this one
        manager.querySelectorAll('.heirgapr-option-default-btn').forEach(btn => {
          btn.classList.remove('active');
        });
        defaultBtn.classList.add('active');
      }
    });

    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'heirgapr-option-delete-btn';
    removeBtn.innerHTML = '✕';
    removeBtn.title = 'Remove option';
    removeBtn.addEventListener('click', () => {
      const allOptions = manager.querySelectorAll('.heirgapr-dropdown-option');
      
      // Prevent deletion if this is the last option
      if (allOptions.length === 1) {
        removeBtn.title = 'Cannot remove the last option';
        removeBtn.style.opacity = '0.5';
        removeBtn.style.cursor = 'not-allowed';
        return;
      }
      
      // If this was the default option, remove the active status
      if (defaultBtn.classList.contains('active')) {
        defaultBtn.classList.remove('active');
      }
      wrapper.remove();
    });

    // Set initial visibility of star button based on enable-default checkbox state
    const enableDefaultCheckbox = document.getElementById('heirgapr-enable-default');
    defaultBtn.style.display = enableDefaultCheckbox?.checked ? 'flex' : 'none';

    // Drag event handlers
    wrapper.addEventListener('dragstart', (e) => {
      wrapper.classList.add('heirgapr-dragging');
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/html', wrapper.innerHTML);
    });

    wrapper.addEventListener('dragend', (e) => {
      wrapper.classList.remove('heirgapr-dragging');
      manager.querySelectorAll('.heirgapr-dropdown-option').forEach(el => {
        el.classList.remove('heirgapr-drag-over');
      });
    });

    wrapper.addEventListener('dragover', (e) => {
      e.preventDefault();
      e.dataTransfer.dropEffect = 'move';
      
      const dragging = manager.querySelector('.heirgapr-dragging');
      if (!dragging) return;
      
      const rect = wrapper.getBoundingClientRect();
      const midY = rect.top + rect.height / 2;
      
      if (e.clientY < midY) {
        // Insert before this item
        manager.insertBefore(dragging, wrapper);
      } else {
        // Insert after this item
        manager.insertBefore(dragging, wrapper.nextElementSibling);
      }
    });

    wrapper.addEventListener('dragleave', (e) => {
      // Only remove on true leave (not entering child elements)
      if (e.target === wrapper) {
        wrapper.classList.remove('heirgapr-drag-over');
      }
    });

    wrapper.addEventListener('drop', (e) => {
      e.preventDefault();
      e.stopPropagation();
      wrapper.classList.remove('heirgapr-drag-over');
    });

    wrapper.appendChild(dragHandle);
    wrapper.appendChild(input);
    wrapper.appendChild(defaultBtn);
    wrapper.appendChild(removeBtn);
    manager.appendChild(wrapper);
  }

  /**
   * Check if type change has data and show warning
   */
  function checkTypeChangeWarning(fieldId, newType) {
    const typeWarning = document.getElementById('heirgapr-type-change-warning');
    const typeSelect = document.getElementById('heirgapr-field-type');
    const originalType = typeSelect.dataset.originalType || '';
    
    // If type hasn't changed, hide warning and return
    if (originalType === newType) {
      typeWarning.style.display = 'none';
      return;
    }
    

    
    // First check conversion impact via new backend endpoint
    ajax('heirgapr_check_type_conversion', {
      field_id: fieldId,
      new_type: newType
    })
    .then(data => {
      if (!data.success) {

        typeWarning.innerHTML = `<strong>❌ Error:</strong> ${data.data?.message || 'Failed to check type conversion'}`;
        typeWarning.style.display = 'block';
        return;
      }
      
      const analysis = data.data;

      
      // No data to worry about - proceed silently
      if (!analysis.has_data) {

        // Mark type change as confirmed so form submission won't try to re-check
        const form = document.getElementById('heirgapr-field-form');
        form.dataset.typeChangeConfirmed = '1';
        typeWarning.style.display = 'none';
        return;
      }
      
      // Safe conversion (Text ↔ Number) - proceed silently
      if (analysis.action === 'proceed') {

        typeWarning.style.display = 'none';
        return;
      }
      
      // Risky conversion - show preview modal for user decision
      if (analysis.action === 'ask_user' || analysis.action === 'remove_all') {

        showConversionPreviewModal(fieldId, originalType, newType, analysis, (confirmed) => {
          if (confirmed) {

            typeWarning.style.display = 'none';
          } else {

            typeSelect.value = originalType;
            typeWarning.style.display = 'none';
          }
        });
        return;
      }
      
      typeWarning.style.display = 'none';
    })
    .catch((err) => {

      typeWarning.innerHTML = `<strong>❌ Error:</strong> Failed to check conversion impact`;
      typeWarning.style.display = 'block';
    });
  }

  /**
   * Modal System - Unified modal management using type-based configurations
   * Types are defined in class-core.php and localized to JavaScript
   * ModalSystem is now defined in gallery.js and available globally
   */
  
  /**
   * Legacy wrapper for createModal - provides backwards compatibility
   * New code should use ModalSystem.create() directly (defined in gallery.js)
   */
  function createModal(htmlContent, buttons = {}) {
    return ModalSystem.create({
      type: 'custom',
      html: htmlContent,
      buttonHandlers: buttons
    });
  }

  /**
   * Show conversion preview modal for type changes with data impact
   */
  function showConversionPreviewModal(fieldId, oldType, newType, analysis, onComplete) {
    const form = document.getElementById('heirgapr-field-form');
    const typeSelect = document.getElementById('heirgapr-field-type');
    
    // Build stats section (only if we have detailed data)
    let statsHtml = '';
    if (analysis.total && analysis.total !== 'unknown' && analysis.total > 0) {
      const convertiblePercent = Math.round((analysis.convertible / analysis.total) * 100);
      const removablePercent = Math.round((analysis.removable / analysis.total) * 100);
      
      statsHtml += `<div style="margin: 12px 0 0 0; padding: 12px; background-color: #f5f5f5; border-radius: 4px;">`;
      statsHtml += `<p style="margin: 0 0 8px 0; font-size: 13px;"><strong>Impact on existing photo data:</strong></p>`;
      
      if (analysis.convertible > 0) {
        statsHtml += `<p style="margin: 4px 0; color: #28a745; font-size: 13px;">✅ ${analysis.convertible} will be converted (${convertiblePercent}%)</p>`;
      }
      
      if (analysis.removable > 0) {
        statsHtml += `<p style="margin: 4px 0; color: #dc3545; font-size: 13px;">❌ ${analysis.removable} will be removed (${removablePercent}%)</p>`;
      }
      
      statsHtml += `</div>`;
    }
    
    // Examples of removable data
    let removedExamplesHtml = '';
    if (analysis.examples_removable && analysis.examples_removable.length > 0) {
      removedExamplesHtml = '<div style="margin-top: 8px; padding: 8px; background-color: #fee; border-left: 3px solid #dc3545; border-radius: 3px;">';
      removedExamplesHtml += '<strong style="color: #721c24; font-size: 13px;">Examples that will be lost:</strong>';
      removedExamplesHtml += '<ul style="margin: 4px 0 0 20px; padding: 0; font-size: 12px; color: #721c24;">';
      analysis.examples_removable.forEach(example => {
        removedExamplesHtml += `<li><code>${example}</code></li>`;
      });
      removedExamplesHtml += '</ul></div>';
    }
    
    const htmlContent = `
      <div class="modal-dialog">
        <div class="modal-content">
          <div class="modal-header">
            <span>⚠️ Change Field Type</span>
            <button type="button" class="btn-close heirgapr-conversion-close" aria-label="Close">&times;</button>
          </div>
          <div class="modal-body">
            <p style="margin-bottom: 8px;">You're changing this field from <strong>${oldType}</strong> to <strong>${newType}</strong>.</p>
            <div style="margin-bottom: 12px; padding: 12px; background-color: #fff3cd; border-left: 3px solid #ffc107; border-radius: 4px;">
              <p style="margin: 0; color: #856404; font-size: 14px;">Your photos have data saved in this field. The type change may affect how these values are stored or displayed.</p>
            </div>
            ${statsHtml}
            ${removedExamplesHtml}
            <p style="margin-top: 12px; padding-top: 12px; border-top: 1px solid #eee; font-size: 13px; color: #666;">
              <strong>Recommendation:</strong> After making this change, please review your photos to ensure all the data displays correctly.
            </p>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary heirgapr-conversion-cancel">Cancel</button>
            <button type="button" class="btn btn-warning heirgapr-conversion-confirm">Change Type</button>
          </div>
        </div>
      </div>
    `;
    
    createModal(htmlContent, {
      '.heirgapr-conversion-close': (closeModal) => {

        typeSelect.value = typeSelect.dataset.originalType;
        form.dataset.typeChangeConfirmed = '0';
        typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        closeModal();
        if (onComplete) onComplete(false);
      },
      '.heirgapr-conversion-cancel': (closeModal) => {

        typeSelect.value = typeSelect.dataset.originalType;
        form.dataset.typeChangeConfirmed = '0';
        typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        closeModal();
        if (onComplete) onComplete(false);
      },
      '.heirgapr-conversion-confirm': (closeModal) => {

        form.dataset.typeChangeConfirmed = '1';
        closeModal();
        form.dispatchEvent(new Event('submit'));
        if (onComplete) onComplete(true);
      }
    });
  }

  /**
   * Show option deletion preview modal for dropdown options
   */
  function showOptionDeletePreview(fieldId, optionId, optionLabel, onComplete) {
    const warningMessage = `
      <strong>Delete option: "${escapeHtml(optionLabel)}"</strong>
      <div style="margin: 12px 0; padding: 12px; background-color: #fff3cd; border-left: 3px solid #ffc107; border-radius: 4px;">
        <p style="margin: 0; color: #856404; font-size: 14px;">Deleting this option cannot be undone. If any photos reference this option, their field values will be cleared.</p>
      </div>
    `;
    
    ModalSystem.create({
      type: 'danger',
      title: 'Delete Option',
      message: warningMessage,
      confirmLabel: 'Delete Option',
      cancelLabel: 'Cancel',
      callbacks: {
        onConfirm: () => {

          if (onComplete) onComplete(true);
        },
        onCancel: () => {

          if (onComplete) onComplete(false);
        }
      }
    });
  }

  /**
   * Create a new custom field
   */
  function createCustomField(form, origField = null) {
    const formData = new FormData(form);
    const name = formData.get('name');
    const enableDefault = document.getElementById('heirgapr-enable-default')?.checked;
    const enableHint = document.getElementById('heirgapr-enable-hint')?.checked;
    
    const data = {
      name: name,
      slug: generateSlug(name), // Auto-generate slug from name
      type: formData.get('type'),
      position: formData.get('position'),
      position_order: 0,  // Default to 0, will be reordered via drag-drop
      default_value: (enableDefault ? formData.get('default_value') : '') || '',
      hint: (enableHint ? formData.get('hint') : '') || ''
    };

    if (data.type === 'dropdown') {
      const optionWrappers = form.querySelectorAll('.heirgapr-dropdown-option');

      
      data.dropdown_options = [];
      let foundDefaultOption = false;
      
      optionWrappers.forEach(wrapper => {
        const input = wrapper.querySelector('input[type="text"]');
        const defaultBtn = wrapper.querySelector('.heirgapr-option-default-btn');
        const val = input.value.trim();
        if (val.length > 0) {
          data.dropdown_options.push(val);
          // Only set default if enable-default is checked AND this option is marked as default
          if (enableDefault && defaultBtn && defaultBtn.classList.contains('active')) {
            // For existing options (with ID from database), use the ID as default_value
            // For new options (no ID), use the label (backend will convert to ID after creating options)
            const optionId = wrapper.dataset.optionId ? parseInt(wrapper.dataset.optionId) : null;
            if (optionId) {
              data.default_value = String(optionId);  // Use ID for existing options

            } else {
              data.default_value = val;  // Use label for new options (will be converted by backend)

            }
            foundDefaultOption = true;
          }
        }
      });
      
      // If enable-default is ON but no option was marked as default, explicitly clear it
      if (enableDefault && !foundDefaultOption) {
        data.default_value = '';

      }
      



      data.dropdown_options.forEach((opt, idx) => {

      });

    }

    const toastMsg = 'Field created successfully';


    ajax('heirgapr_create_custom_metadata_field', data)
      .then(responseData => {

        
        if (!responseData.success) {

          const errorMsg = responseData.data?.message || 'Unknown error';
          const formError = document.getElementById('heirgapr-form-error');
          const errorMessage = document.getElementById('heirgapr-error-message');
          errorMessage.textContent = errorMsg;
          formError.style.display = 'block';
          formError.scrollIntoView({ behavior: 'smooth', block: 'center' });
          return;
        }
        
        closeCustomModal();
        try {
          loadCustomMetadataFields();
        } catch (err) {

          showToast('Field created but error loading list: ' + err.message, {type: 'warning'});
          return;
        }

      showToast(heirgaprDashboard.i18n.fieldCreated, {type: 'success'});
      })
      .catch(err => {

        showToast('Error creating field: ' + (err.message || 'Unknown error'), {type: 'error'});
      });
  }

  /**
   * Update an existing custom field
   */
  function updateCustomField(form, fieldId, confirmTypeChange, isSlugUnlocked = false) {
    const formData = new FormData(form);
    const name = formData.get('name');
    
    // For locked fields, read type/position from data attributes since the inputs are disabled
    // and FormData skips disabled fields
    const typeSelect = document.getElementById('heirgapr-field-type');
    const positionSelect = document.getElementById('heirgapr-field-position');
    
    let typeValue = formData.get('type');
    let positionValue = formData.get('position');
    
    // If disabled (field is locked), use the data attribute values
    if (typeSelect?.disabled && typeSelect?.dataset?.originalType) {
      typeValue = typeSelect.dataset.originalType;
    }
    if (positionSelect?.disabled && positionSelect?.dataset?.originalPosition) {
      positionValue = positionSelect.dataset.originalPosition;
    }
    
    const enableDefault = document.getElementById('heirgapr-enable-default')?.checked;
    const enableHint = document.getElementById('heirgapr-enable-hint')?.checked;
    



    
    const data = {
      id: fieldId,
      name: name,
      type: typeValue,
      position: positionValue,
      default_value: (enableDefault ? formData.get('default_value') : '') || '',
      hint: (enableHint ? formData.get('hint') : '') || '',
      confirm_type_change: confirmTypeChange ? 1 : 0
      // Note: position_order is NOT included - preserved from database
      // and only changed via drag-and-drop reordering
    };

    // Only regenerate slug if field is unlocked (slug_lock = 0) AND name changed
    if (isSlugUnlocked) {
      // Get the current field to check if name actually changed
      const currentField = document.querySelector('[data-field-id="' + fieldId + '"]')?.dataset;
      if (!currentField || currentField.fieldName !== name) {
        data.slug = generateSlug(name);
      }
    }

    // Collect dropdown options including IDs for potential reordering
    let optionIds = [];
    if (data.type === 'dropdown') {
      const optionWrappers = form.querySelectorAll('.heirgapr-dropdown-option');
      data.dropdown_options = [];
      let foundDefaultOption = false;
      

      
      optionWrappers.forEach((wrapper, index) => {
        const input = wrapper.querySelector('input[type="text"]');
        const defaultBtn = wrapper.querySelector('.heirgapr-option-default-btn');
        const val = input.value.trim();
        const dataAttrValue = wrapper.dataset.optionId;
        const optId = wrapper.dataset.optionId ? parseInt(wrapper.dataset.optionId) : null;
        const originalLabel = wrapper.dataset.originalLabel;
        
        // Debug: log raw HTML to see what's in the DOM


        
        // Only collect non-empty options
        if (val.length > 0) {
          // For locked fields: include the option ID so backend can detect deletions
          // For new fields: no ID, just the string value
          if (optId) {
            data.dropdown_options.push({ id: optId, label: val });
          } else {
            data.dropdown_options.push(val);
          }
          
          // Only set default if enable-default is checked AND this option is marked as default
          if (enableDefault && defaultBtn && defaultBtn.classList.contains('active')) {
            // For existing options (with ID from database), use the ID as default_value
            // For new options (no ID), use the label (backend will convert to ID after creating options)
            if (optId) {
              data.default_value = String(optId);  // Use ID for existing options

            } else {
              data.default_value = val;  // Use label for new options (will be converted by backend)

            }
            foundDefaultOption = true;
          }
        }
        
        // Collect option IDs for reordering (will only exist for existing options from DB)
        if (optId) {
          optionIds.push(optId);

        } else {

        }
      });
      

      
      // If enable-default is ON but no option was marked as default, explicitly clear it
      if (enableDefault && !foundDefaultOption) {
        data.default_value = '';
      }
      
      // Check if reorder actually happened by comparing to initial order
      const initialOptionIdsStr = form.dataset.initialOptionIds;
      const initialOptionIds = initialOptionIdsStr ? JSON.parse(initialOptionIdsStr) : [];


      
      const orderChanged = JSON.stringify(optionIds) !== JSON.stringify(initialOptionIds);

      form.dataset.shouldReorder = orderChanged ? '1' : '0';
    }


    ajax('heirgapr_update_custom_metadata_field', data)
      .then(responseData => {

        
        if (!responseData.success) {

          const errorMsg = responseData.data?.message || 'Unknown error';
          const formError = document.getElementById('heirgapr-form-error');
          const errorMessage = document.getElementById('heirgapr-error-message');
          errorMessage.textContent = errorMsg;
          formError.style.display = 'block';
          formError.scrollIntoView({ behavior: 'smooth', block: 'center' });
          return;
        }
        

        
        // After field update, handle option reordering if needed
        // Option reordering is now supported for all fields (locked or not)
        // but ONLY if the option order actually changed
        const shouldReorder = form.dataset.shouldReorder === '1';

        
        if (shouldReorder && optionIds.length > 0) {

          return ajax('heirgapr_reorder_custom_metadata_options', {
            field_id: fieldId,
            option_ids: optionIds
          })
          .then(reorderData => {

            closeCustomModal();
            loadCustomMetadataFields();
            showToast('Field updated and options reordered successfully', {type: 'success'});
          })
          .catch(err => {

            closeCustomModal();
            loadCustomMetadataFields();
            showToast('Field updated (reorder failed: ' + (err.data?.data?.message || err.message) + ')', {type: 'warning'});
          });
        } else {

          closeCustomModal();
          loadCustomMetadataFields();
          showToast('Field updated successfully', {type: 'success'});
        }
      })
      .catch(err => {

        showToast('Error updating field: ' + (err.message || 'Unknown error'), {type: 'error'});
      });
  }

  /**
   * Confirm and delete a custom field
   */
  function confirmDeleteField(field) {
    const hasData = field.has_data;
    let message = `<p>Delete field "<strong>${field.name}</strong>"?</p>`;
    
    if (hasData) {
      message += '<div style="margin-top: 16px; padding: 12px; background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px;">'
        + '<p style="margin: 0 0 8px 0; color: #856404;"><strong>⚠️ Warning:</strong></p>'
        + '<p style="margin: 0; color: #856404; font-size: 0.9em;">Deleting this field will permanently remove all associated metadata from every image using this custom field. This action cannot be undone.</p>'
        + '</div>';
    } else {
      message += '<div style="margin-top: 12px; padding: 10px; background: #d1ecf1; border-left: 4px solid #0c5460; border-radius: 4px;">'
        + '<p style="margin: 0; color: #0c5460; font-size: 0.9em;">ℹ️ This field has no data and can be deleted safely.</p>'
        + '</div>';
    }

    showConfirmModal(
      'Delete Custom Field',
      message,
      () => deleteCustomField(field.id, hasData),
      'Delete',
      'Cancel',
      'btn-danger'
    );
  }

  /**
   * Delete a custom field
   */
  function deleteCustomField(fieldId, purgeData) {
    ajax('heirgapr_delete_custom_metadata_field', {
      id: fieldId,
      purge_data: purgeData ? 1 : 0
    })
      .then(data => {
        if (handleAjaxError(data)) return;
        loadCustomMetadataFields();
        showToast('Field deleted successfully', {type: 'success'});
      })
      .catch(err => {

        showToast('Error deleting field', {type: 'error'});
      });
  }

  /**
   * Reorder fields based on drag and drop
   */
  function reorderFields(draggedId, targetId) {
    // For now, we'll just trigger a refresh
    // In a full implementation, this would calculate position_order
    ajax('heirgapr_reorder_custom_metadata_fields', {
      moved_id: draggedId,
      target_id: targetId
    })
      .then(data => {
        if (handleAjaxError(data)) return;
        loadCustomMetadataFields();
      })
      .catch(err => {

        showToast('Error reordering fields', {type: 'error'});
      });
  }

  /**
   * Reorder fields based on drag and drop
   */
  function reorderFields(draggedId, targetId) {
    // For now, we'll just trigger a refresh
    // In a full implementation, this would calculate position_order
    ajax('heirgapr_reorder_custom_metadata_fields', {
      moved_id: draggedId,
      target_id: targetId
    })
      .then(data => {
        if (handleAjaxError(data)) return;
        loadCustomMetadataFields();
      })
      .catch(err => {

        showToast('Error reordering fields', {type: 'error'});
      });
  }

  /**
   * Show custom modal for field editing
   */
  function showCustomModal(html, onShown = null) {
    const wrapper = document.createElement('div');
    wrapper.innerHTML = html;
    const modalElement = wrapper.firstElementChild;
    document.body.appendChild(modalElement);
    
    // Add click handler to close modal when clicking on backdrop
    modalElement.addEventListener('click', (e) => {
      if (e.target === modalElement) {
        closeCustomModal();
      }
    });
    
    if (onShown) onShown();
  }

  /**
   * Close custom modal
   */
  function closeCustomModal() {
    const modal = document.querySelector('#heirgapr-field-modal');
    if (modal) {
      modal.closest('.heirloom-ui')?.remove();
    }
  }

  // Expose to global scope for inline onclick handlers
  window.closeCustomModal = closeCustomModal;

  /**
   * Share dialog for albums and people
   * Creates a share link for the given album or person
   */
  window.showShareDialog = function(type, targetId, targetName) {
    // Default: 7 days for free, configured for pro
    const expiration = heirgaprDashboard?.shareExpirationDays || 30;
    
    // Create the share first
    const data = {
      type: type,
      target_id: parseInt(targetId),
      expiration_days: expiration
    };
    

    ajax('heirgapr_create_share', data)
      .then(res => {

        if (res.success && res.data?.share_url) {
          const shareUrl = res.data.share_url;
          const shareTitle = `${type === 'album' ? 'Album' : 'Person'}: ${targetName}`;
          const shareText = `Check out this ${type === 'album' ? 'album' : 'person'} from our family gallery!`;
          
          // Show custom share dialog
          const modal = document.createElement('div');
          modal.className = 'heirgapr-share-modal';
          
          modal.innerHTML = `
            <div class="heirgapr-share-modal-content">
              <div class="heirgapr-share-modal-header">
                <h3>Share ${type === 'album' ? 'Album' : 'Person'}</h3>
                <button type="button" class="btn-close" aria-label="Close">&times;</button>
              </div>
              
              <div class="heirgapr-share-modal-body">
                <div class="heirgapr-share-modal-info">
                  <strong>✨ Share with Anyone:</strong> This link can be shared with anyone, even those without an account. They can view this ${type === 'album' ? 'album' : 'person'} without logging in.
                </div>
                
                <div class="heirgapr-share-modal-url-box">
                  <p>${shareUrl.replace(/</g, '&lt;').replace(/>/g, '&gt;')}</p>
                </div>
                
                <p class="heirgapr-share-modal-description">What would you like to do?</p>
              </div>
              
              <div class="heirgapr-share-modal-footer">
                <button type="button" class="btn btn-secondary" id="heirgapr-share-cancel-btn">Cancel</button>
                <button type="button" class="btn btn-secondary" id="heirgapr-share-copy-btn">📋 Copy Link</button>
                <button type="button" class="btn btn-primary" id="heirgapr-share-share-btn">↗️ Share</button>
              </div>
            </div>
          `;
          
          // Create backdrop
          const backdrop = document.createElement('div');
          backdrop.className = 'heirgapr-share-backdrop';
          
          document.body.appendChild(backdrop);
          document.body.appendChild(modal);
          
          const copyBtn = document.getElementById('heirgapr-share-copy-btn');
          const shareBtn = document.getElementById('heirgapr-share-share-btn');
          const cancelBtn = document.getElementById('heirgapr-share-cancel-btn');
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
                text: shareText,
                url: shareUrl
              }).then(() => {
                closeModal();
              }).catch(err => {
                if (err.name !== 'AbortError') {
                  // User cancelled share, keep modal open
                }
              });
            } else {
        showToast(heirgaprDashboard.i18n.shareNotAvailable, 'info');
              closeModal();
            }
          });
          
          cancelBtn.addEventListener('click', closeModal);
          if (closeBtn) {
            closeBtn.addEventListener('click', closeModal);
          }
          
          // Close on backdrop click
          backdrop.addEventListener('click', closeModal);
        } else {
          showToast(heirgaprDashboard.i18n.shareCreationFailed, 'error');
        }
      })
      .catch(err => {
        showToast(heirgaprDashboard.i18n.errorCreatingShare, 'error');
      });
  };
  
  // ========================================
  // COLLECTIONS MANAGEMENT (Pro Feature)
  // ========================================
  
  function initializeCollections() {
    const ctaArea = document.getElementById('heirgapr-collections-cta-area');
    
    if (!ctaArea) return;
    
    // Hide Collections section entirely for restricted users
    if (heirgaprDashboard.isUserRestricted) {
      ctaArea.style.display = 'none';
      return;
    }
    
    // Load collections and manage CTA/list visibility
    window.loadCollections = function() {
      ajax('heirgapr_get_collections')
        .then(data => {
          if (data.success) {
            const collections = data.data.collections || [];
            if (collections.length === 0) {
              renderCollectionsCTA();
            } else {
              renderCollectionsList(collections);
            }
          } else {
            ctaArea.innerHTML = '<p style="color:#ef4444;">Error loading collections</p>';
          }
        })
        .catch(() => {
          ctaArea.innerHTML = '<p style="color:#ef4444;">Network error</p>';
        });
    };
    
    // Initial load
    window.loadCollections();
    
    /**
     * Render CTA for first collection
     */
    function renderCollectionsCTA() {
      ctaArea.innerHTML = `
        <div class="heirgapr-alert-box heirgapr-alert-info" style="margin-bottom: 24px;">
          <div style="text-align: center; padding: 20px;">
            <h3 style="margin-top: 0; color: #333;">📂 Organize with Collections</h3>
            <p style="color: #666; margin: 12px 0;">Group your albums together for easier browsing and management. Restricted users can have access to specific collections.</p>
            <button id="heirgapr-add-collection-cta-btn" class="btn btn-primary">Create Your First Collection</button>
          </div>
        </div>
      `;
      
      const ctaBtn = document.getElementById('heirgapr-add-collection-cta-btn');
      if (ctaBtn) {
        ctaBtn.addEventListener('click', () => window.addCollection());
      }
    }
    
    /**
     * Render collections list with header and add button
     */
    function renderCollectionsList(collections) {
      ctaArea.innerHTML = `
        <div class="heirgapr-alert-box heirgapr-alert-info" style="margin-bottom: 24px;">
          <div class="heirgapr-manage-header">
            <h3 class="heirgapr-manage-column-title">📂 Collections <span class="heirgapr-manage-count">${collections.length}</span></h3>
            <button id="heirgapr-add-collection-btn" class="btn btn-primary">+ Add Collection</button>
          </div>
          <p class="heirgapr-manage-desc">Organize albums into collections for easier management</p>
          <div class="heirgapr-manage-list" id="heirgapr-collections-list">
            ${collections.map(collection => `
              <div class="heirgapr-list-item" data-collection-id="${collection.ID}">
                <div class="heirgapr-list-item-info">
                  <span class="heirgapr-list-item-name">${escapeHtml(collection.name)}</span>
                  <small class="heirgapr-list-item-count">${collection.album_count} ${collection.album_count === 1 ? 'album' : 'albums'}</small>
                </div>
                <div class="heirgapr-list-item-actions">
                  <button class="heirgapr-edit-collection-btn heirgapr-icon-btn" data-collection-id="${collection.ID}" data-collection-name="${collection.name}" title="Edit collection">✏️</button>
                  <button class="heirgapr-delete-collection-btn heirgapr-icon-btn" data-collection-id="${collection.ID}" data-collection-name="${collection.name}" title="Delete collection">🗑️</button>
                </div>
              </div>
            `).join('')}
          </div>
        </div>
      `;
      
      // Event delegation for collection buttons
      const collectionsList = document.getElementById('heirgapr-collections-list');
      if (collectionsList) {
        collectionsList.addEventListener('click', (e) => {
          const btn = e.target.closest('button');
          if (!btn) return;
          if (btn.classList.contains('heirgapr-edit-collection-btn')) {
            window.editCollection(btn.dataset.collectionId);
          }
          if (btn.classList.contains('heirgapr-delete-collection-btn')) {
            window.deleteCollection(btn.dataset.collectionId, btn.dataset.collectionName);
          }
        });
      }
      
      // Add collection button
      const addCollectionBtn = document.getElementById('heirgapr-add-collection-btn');
      if (addCollectionBtn) {
        addCollectionBtn.addEventListener('click', () => window.addCollection());
      }
    }
  }
  
  /**
   * Add new collection (wrapper for editCollection)
   */
  window.addCollection = function() {
    window.editCollection(null);
  };
  
  /**
   * Show collection modal for add/edit
   */
  window.editCollection = function(collectionId) {
    const isEditMode = !!collectionId;
    
    if (isEditMode) {
      // Fetch collection data for edit
      ajax('heirgapr_get_collection', { collection_id: collectionId })
        .then(data => {
          if (handleAjaxError(data)) return;
          if (!data.success || !data.data?.collection) {
            throw new Error(data.data?.message || data.message || 'Invalid collection response');
          }
          _renderCollectionForm(collectionId, data.data.collection);
        })
        .catch(err => {
          console.error('Error loading collection details:', err);
          showToast('Error loading collection details', 'error');
        });
    } else {
      // Add mode
      _renderCollectionForm(null, {
        name: '',
        description: '',
        album_ids: []
      });
    }
  };
  
  function _getCollectionPickerAlbums(data) {
    if (handleAjaxError(data)) return null;
    return getCollectionPickerAlbums(data);
  }

  function _showCollectionAlbumsError(err) {
    console.error('Error loading collection albums:', err);
    showToast('Error loading albums', 'error');
  }

  function _renderCollectionForm(collectionId, collectionData) {
    const isEditMode = !!collectionId;
    const title = isEditMode ? `Edit Collection: ${collectionData.name}` : 'Add a Collection';
    const confirmBtnText = isEditMode ? 'Save' : 'Add Collection';
    const albumIds = normalizePhpArray(collectionData.album_ids, 'collection album IDs');
    if (!albumIds.every(id => Number.isSafeInteger(id) && id > 0)) {
      throw new TypeError('Invalid collection album ID');
    }
    
    // Build current albums list section (only show if editing and collection has albums)
    const currentAlbumsSection = isEditMode && albumIds.length > 0 ? `
      <div class="heirgapr-current-albums-section">
        <label id="heirgapr-current-albums-toggle" class="heirgapr-current-albums-toggle">
          <span class="heirgapr-current-albums-icon">+</span>
          <strong>Current Albums</strong> (${albumIds.length})
        </label>
        <div id="heirgapr-current-albums-list" class="heirgapr-current-albums-list">
          <p style="text-align: center; color: #999; font-size: 14px;">Loading albums...</p>
        </div>
      </div>
    ` : '';
    
    const body = `
      <div class="heirgapr-edit-collection-form">
        <!-- Error Message -->
        <div class="heirgapr-confirm-error" style="display: none; padding: 12px; margin-bottom: 12px; background-color: #fee; border: 1px solid #f99; border-radius: 4px; color: #c33; font-size: 14px;"></div>
        
        <!-- Collection Name -->
        <div class="heirgapr-edit-collection-form-section">
          <label>Collection Name <span style="color:#ef4444;">*</span></label>
          <input type="text" id="heirgapr-collection-name-input" value="${collectionData.name}" placeholder="Collection name" />
        </div>
        
        <!-- Collection Description -->
        <div class="heirgapr-edit-collection-form-section">
          <label>Description</label>
          <textarea id="heirgapr-collection-description-input" placeholder="Collection description...">${collectionData.description || ''}</textarea>
        </div>
        
        <!-- Current Albums (Expandable) -->
        ${currentAlbumsSection}
        
        <!-- Manage Albums Button -->
        <div class="heirgapr-edit-collection-form-section">
          <button type="button" id="heirgapr-manage-albums-btn" class="heirgapr-btn heirgapr-btn-secondary" style="width: auto;">Manage Albums</button>
        </div>
        
        <!-- Add People to Collection (Add mode only) -->
        ${!isEditMode ? `
        <div class="heirgapr-edit-collection-form-section">
          <label class="heirgapr-checkbox-label">
            <input id="heirgapr-add-all-people" type="checkbox" checked />
            <span>Add all existing people to new collection</span>
          </label>
          <small style="color: #999; display: block; margin-top: 6px;">If unchecked, you can assign people to this collection later in "Manage People"</small>
        </div>
        ` : ''}
        
        <!-- Hidden field to store selected album IDs -->
        <input type="hidden" id="heirgapr-collection-album-ids" value="${JSON.stringify(albumIds)}" />
      </div>
    `;
    
    // Show modal with validation callback
    const modal = showModal(title, body, (displayError) => {
      const nameInput = document.getElementById('heirgapr-collection-name-input');
      const errorDiv = document.querySelector('.heirgapr-confirm-error');
      const descInput = document.getElementById('heirgapr-collection-description-input');
      const albumIdsInput = document.getElementById('heirgapr-collection-album-ids');
      
      // Clear previous errors
      if (errorDiv) {
        errorDiv.textContent = '';
        errorDiv.style.display = 'none';
      }
      nameInput.classList.remove('is-invalid');
      
      // Validate name
      const newName = nameInput.value.trim();
      const maxLen = window.heirgapr_MAX_NAME_LENGTH || 32;
      
      if (!newName) {
        const error = 'Collection name is required';
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        nameInput.classList.add('is-invalid');
        nameInput.focus();
        return false;
      }
      
      if (newName.length > maxLen) {
        const error = `Collection name cannot exceed ${maxLen} characters`;
        if (errorDiv) {
          errorDiv.textContent = error;
          errorDiv.style.display = 'block';
          errorDiv.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        nameInput.classList.add('is-invalid');
        nameInput.focus();
        return false;
      }
      
      const newDescription = descInput.value.trim();
      const albumIds = JSON.parse(albumIdsInput.value || '[]');
      
      if (isEditMode) {
        // Edit mode
        ajax('heirgapr_edit_collection', {
          collection_id: collectionId,
          name: newName,
          description: newDescription,
          album_ids: albumIds
        })
        .then(data => {
          if (handleAjaxError(data)) {
            displayError(data.data?.message || 'Failed to update collection');
            return false;
          }
          if (data.success) {
            window.loadCollections();
            dispatchDataChangeEvent('collectionUpdated');
            showToast(heirgaprDashboard.i18n.collectionUpdated, {type: 'success'});
            // Close the modal by removing the parent heirgapr-modal element
            const modal = document.querySelector('.heirgapr-modal');
            if (modal) modal.remove();
            return true;
          } else {
            displayError(data.data?.message || 'Failed to update collection');
            return false;
          }
        })
        .catch(err => {
          displayError('Network error');
          return false;
        });
      } else {
        // Add mode
        const addAllPeopleCheckbox = document.getElementById('heirgapr-add-all-people');
        const addAllPeople = addAllPeopleCheckbox ? addAllPeopleCheckbox.checked : true;
        
        ajax('heirgapr_add_collection', {
          name: newName,
          description: newDescription,
          album_ids: albumIds,
          add_all_people: addAllPeople ? '1' : '0'
        })
        .then(data => {
          if (handleAjaxError(data)) {
            displayError(data.data?.message || 'Failed to create collection');
            return false;
          }
          if (data.success) {
            window.loadCollections();
            dispatchDataChangeEvent('collectionAdded');
            showToast(heirgaprDashboard.i18n.collectionCreated, {type: 'success'});
            // Close the modal by removing the parent heirgapr-modal element
            const modal = document.querySelector('.heirgapr-modal');
            if (modal) modal.remove();
            return true;
          } else {
            displayError(data.data?.message || 'Failed to create collection');
            return false;
          }
        })
        .catch(err => {
          displayError('Network error');
          return false;
        });
      }
      
      return false; // Callback will handle close
    }, confirmBtnText, 'Cancel', 'btn-primary');
    
    // Handle "Manage Albums" button click
    setTimeout(() => {
      // Handle current albums toggle (expand/collapse)
      const currentAlbumsToggle = document.getElementById('heirgapr-current-albums-toggle');
      const currentAlbumsList = document.getElementById('heirgapr-current-albums-list');
      
      if (currentAlbumsToggle && currentAlbumsList && isEditMode) {
        currentAlbumsToggle.addEventListener('click', (e) => {
          e.preventDefault();
          const computedDisplay = window.getComputedStyle(currentAlbumsList).display;
          const isHidden = computedDisplay === 'none' || currentAlbumsList.style.display === 'none';
          const toggleIcon = currentAlbumsToggle.querySelector('.heirgapr-current-albums-icon');
          
          if (isHidden) {
            // Load and display current albums
            ajax('heirgapr_get_albums_for_collection_picker', { collection_id: collectionId || 0 })
              .then(data => {
                const albums = _getCollectionPickerAlbums(data);
                if (!albums) return;

                const currentIds = JSON.parse(document.getElementById('heirgapr-collection-album-ids').value || '[]');
                const currentAlbums = albums
                  .filter(album => currentIds.includes(album.id))
                  .sort((a, b) => a.name.localeCompare(b.name));
                
                if (currentAlbums.length === 0) {
                  currentAlbumsList.innerHTML = '<p style="color: #999; font-size: 14px;">No albums in this collection</p>';
                } else {
                  const albumsHtml = currentAlbums
                    .map(album => `<li>${escapeHtml(album.name)}</li>`)
                    .join('');
                  currentAlbumsList.innerHTML = `<ul>${albumsHtml}</ul>`;
                }
                
                currentAlbumsList.style.display = 'block';
                if (toggleIcon) toggleIcon.textContent = '−';
              })
              .catch(_showCollectionAlbumsError);
          } else {
            // Hide list
            currentAlbumsList.style.display = 'none';
            if (toggleIcon) toggleIcon.textContent = '+';
          }
        });
      }
      
      const manageAlbumsBtn = document.getElementById('heirgapr-manage-albums-btn');
      if (manageAlbumsBtn) {
        manageAlbumsBtn.addEventListener('click', () => {
          _showAlbumPickerModal(collectionId, (selectedIds) => {
            const albumIdsInput = document.getElementById('heirgapr-collection-album-ids');
            albumIdsInput.value = JSON.stringify(selectedIds);
            
            // If current albums section doesn't exist but we now have albums, create it
            let currentAlbumsSection = document.querySelector('.heirgapr-current-albums-section');
            if (!currentAlbumsSection && selectedIds.length > 0) {
              // Fetch current albums and create the section
              ajax('heirgapr_get_albums_for_collection_picker', { collection_id: collectionId || 0 })
                .then(data => {
                  const albums = _getCollectionPickerAlbums(data);
                  if (!albums) return;

                  const currentAlbums = albums
                    .filter(album => selectedIds.includes(album.id))
                    .sort((a, b) => a.name.localeCompare(b.name));
                  
                  const albumsListHtml = currentAlbums
                    .map(album => `<li>${escapeHtml(album.name)}</li>`)
                    .join('');
                  
                  const newSection = `
                    <div class="heirgapr-current-albums-section">
                      <label id="heirgapr-current-albums-toggle" class="heirgapr-current-albums-toggle">
                        <span class="heirgapr-current-albums-icon">+</span>
                        <strong>Current Albums</strong> (${selectedIds.length})
                      </label>
                      <div id="heirgapr-current-albums-list" class="heirgapr-current-albums-list">
                        <ul>${albumsListHtml}</ul>
                      </div>
                    </div>
                  `;
                  
                  // Insert before the manage albums button section
                  const manageButtonSection = document.querySelector('.heirgapr-edit-collection-form-section:has(#heirgapr-manage-albums-btn)');
                  if (manageButtonSection) {
                    manageButtonSection.insertAdjacentHTML('beforebegin', newSection);
                    
                    // Re-attach toggle handler for the new section
                    const newToggle = document.getElementById('heirgapr-current-albums-toggle');
                    const newList = document.getElementById('heirgapr-current-albums-list');
                    if (newToggle && newList) {
                      newToggle.addEventListener('click', (e) => {
                        e.preventDefault();
                        const computedDisplay = window.getComputedStyle(newList).display;
                        const isHidden = computedDisplay === 'none' || newList.style.display === 'none';
                        const toggleIcon = newToggle.querySelector('.heirgapr-current-albums-icon');
                        
                        if (isHidden) {
                          newList.style.display = 'block';
                          if (toggleIcon) toggleIcon.textContent = '−';
                        } else {
                          newList.style.display = 'none';
                          if (toggleIcon) toggleIcon.textContent = '+';
                        }
                      });
                    }
                  }
                });
            } else if (currentAlbumsSection && selectedIds.length === 0) {
              // Remove current albums section if no albums selected
              currentAlbumsSection.remove();
            } else if (currentAlbumsSection) {
              // Update existing section with new count and album list
              const toggleLabel = currentAlbumsSection.querySelector('label');
              if (toggleLabel) {
                toggleLabel.innerHTML = `
                  <span class="heirgapr-current-albums-icon">+</span>
                  <strong>Current Albums</strong> (${selectedIds.length})
                `;
              }
              
              // Update the album list if it exists
              const currentAlbumsList = currentAlbumsSection.querySelector('.heirgapr-current-albums-list');
              if (currentAlbumsList) {
                // Fetch updated albums and refresh the list
                ajax('heirgapr_get_albums_for_collection_picker', { collection_id: collectionId || 0 })
                  .then(data => {
                    const albums = _getCollectionPickerAlbums(data);
                    if (!albums) return;

                    const currentAlbums = albums
                      .filter(album => selectedIds.includes(album.id))
                      .sort((a, b) => a.name.localeCompare(b.name));
                    
                    if (currentAlbums.length === 0) {
                      currentAlbumsList.innerHTML = '<p style="color: #999; font-size: 14px;">No albums in this collection</p>';
                    } else {
                      const albumsHtml = currentAlbums
                        .map(album => `<li>${escapeHtml(album.name)}</li>`)
                        .join('');
                      currentAlbumsList.innerHTML = `<ul>${albumsHtml}</ul>`;
                    }
                  })
                  .catch(_showCollectionAlbumsError);
              }
            }
            
            manageAlbumsBtn.textContent = 'Manage Albums';
          });
        });
      }
    }, 50);
  }
  
  /**
   * Show album picker modal for selecting albums to add to collection
   */
  function _showAlbumPickerModal(collectionId, callback) {
    ajax('heirgapr_get_albums_for_collection_picker', { collection_id: collectionId || 0 })
      .then(data => {
        const albums = _getCollectionPickerAlbums(data);
        if (!albums) return;
        
        // Build checkboxes for each album
        const checkboxesHtml = albums.map(album => `
          <div style="margin-bottom: 12px; padding: 8px; background: #f5f5f5; border-radius: 4px;">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 14px;">
              <input type="checkbox" class="heirgapr-album-picker-checkbox" data-album-id="${album.id}" ${album.in_collection ? 'checked' : ''} />
              <span>${escapeHtml(album.name)}</span>
              <small style="color: #999; margin-left: auto;">${album.count || 0} images</small>
            </label>
          </div>
        `).join('');
        
        const body = `
          <div class="heirgapr-album-picker">
            <p style="margin-bottom: 16px; color: #666; font-size: 14px;">Select the albums you want to include in this collection:</p>
            <div>
              ${checkboxesHtml || '<p style="text-align: center; color: #999;">No albums available</p>'}
            </div>
          </div>
        `;
        
        showModal('Select Albums', body, (displayError) => {
          const checkboxes = document.querySelectorAll('.heirgapr-album-picker-checkbox');
          const selectedIds = Array.from(checkboxes)
            .filter(cb => cb.checked)
            .map(cb => parseInt(cb.dataset.albumId));
          
          // If editing an existing collection, save immediately
          if (collectionId) {
            const nameInput = document.getElementById('heirgapr-collection-name-input');
            const descInput = document.getElementById('heirgapr-collection-description-input');
            
            ajax('heirgapr_edit_collection', {
              collection_id: collectionId,
              name: nameInput.value.trim(),
              description: descInput.value.trim(),
              album_ids: selectedIds
            })
            .then(data => {
              if (handleAjaxError(data)) {
                displayError('Failed to update albums: ' + (data.data?.message || 'Unknown error'));
                return false;
              }
              if (data.success) {
                showToast(heirgaprDashboard.i18n.albumsUpdated, {type: 'success'});
                
                // Update the list item count in the collections list
                const listItem = document.querySelector(`[data-collection-id="${collectionId}"]`);
                if (listItem) {
                  const countElement = listItem.querySelector('.heirgapr-list-item-count');
                  if (countElement) {
                    const newCount = selectedIds.length;
                    countElement.textContent = `${newCount} ${newCount === 1 ? 'album' : 'albums'}`;
                  }
                }
                
                // Reset the "Manage Albums" button to default state
                const manageAlbumsBtn = document.getElementById('heirgapr-manage-albums-btn');
                if (manageAlbumsBtn) {
                  manageAlbumsBtn.textContent = 'Manage Albums';
                }
                
                callback(selectedIds);
                return true; // Close modal
              } else {
                displayError(data.data?.message || 'Failed to update albums');
                return false;
              }
            })
            .catch(err => {
              displayError('Network error updating albums');
              return false;
            });
          } else {
            // Add mode - just update the form field
            callback(selectedIds);
            return true; // Close modal
          }
        }, 'Update', 'Cancel', 'btn-primary');
      })
      .catch(_showCollectionAlbumsError);
  }
  
  /**
   * Delete collection with confirmation
   */
  window.deleteCollection = function(collectionId, collectionName) {
    showModal(
      'Delete Collection?',
      `<p>Are you sure you want to delete "<strong>${collectionName}</strong>"?</p><p style="color:#999; font-size:14px;">This will not delete the albums themselves.</p>`,
      (displayError) => {
        ajax('heirgapr_delete_collection', { collection_id: collectionId })
          .then(data => {
            if (handleAjaxError(data)) {
              displayError(data.data?.message || 'Failed to delete collection');
              return false;
            }
            if (data.success) {
              window.loadCollections();
              // Refresh user list to update blocked/restricted status after a small delay
              if (typeof window.loadUsers === 'function') {
                setTimeout(() => window.loadUsers(), 100);
              }
              dispatchDataChangeEvent('collectionDeleted');
              showToast('Collection deleted successfully', {type: 'success'});
              return true;
            } else {
              displayError(data.data?.message || 'Failed to delete collection');
              return false;
            }
          })
          .catch(err => {
            displayError('Network error');
            return false;
          });
      },
      'Delete',
      'Cancel'
    );
  };

  // ========================================
  // DISABLED TAB HANDLER (Pro-only tabs)
  // ========================================
  function initDisabledTabHandler() {
    document.addEventListener('click', (e) => {
      // Check if the clicked element is a disabled tab
      const button = e.target.closest('[data-heirloom-toggle="disabled-tab"]');
      if (!button) return;
      
      e.preventDefault();
      e.stopPropagation();
      
      // Show upgrade modal
      showUpgradeModal('Gallery Analytics is a Pro feature. Track engagement, views, likes, and comments across your collection.');
    });
  }
  
  // ========================================
  // START INITIALIZATION
  // ========================================
  
  // Wait for dependencies from gallery.js
  waitForDependencies();
  
  // Initialize disabled tab handler
  initDisabledTabHandler();
})();
