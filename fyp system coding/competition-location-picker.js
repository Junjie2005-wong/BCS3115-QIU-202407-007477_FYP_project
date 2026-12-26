(() => {
  const locationInputs = document.querySelectorAll('input[name="location"]');
  if (!locationInputs.length) return;

  const apiKey = String(window.TAEKWONDO_GOOGLE_MAPS_API_KEY || '').trim();
  let googleMapsPromise;

  function loadGoogleMaps() {
    if (window.google?.maps) return Promise.resolve(window.google.maps);
    if (!apiKey) return Promise.reject(new Error('Google Maps API key is not configured.'));
    if (googleMapsPromise) return googleMapsPromise;

    googleMapsPromise = new Promise((resolve, reject) => {
      const callbackName = `taekwondoGoogleMapsReady${Date.now()}`;
      window[callbackName] = () => {
        delete window[callbackName];
        window.google?.maps ? resolve(window.google.maps) : reject(new Error('Google Maps did not initialize.'));
      };
      const script = document.createElement('script');
      script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&libraries=places&callback=${callbackName}`;
      script.async = true;
      script.onerror = () => {
        delete window[callbackName];
        googleMapsPromise = null;
        reject(new Error('Google Maps could not be loaded.'));
      };
      document.head.appendChild(script);
    });
    return googleMapsPromise;
  }

  locationInputs.forEach((input, index) => {
    const field = input.closest('.field');
    if (!field) return;

    input.maxLength = 150;
    if (!input.placeholder) input.placeholder = 'Enter a venue or choose on Google Maps';

    const inputRow = document.createElement('div');
    inputRow.className = 'location-input-row';
    field.insertBefore(inputRow, input);
    inputRow.appendChild(input);

    const pickerId = input.id || `competition-location-${index}`;
    const panelId = `${pickerId}-map-panel`;
    const searchId = `${pickerId}-map-search`;
    const mapId = `${pickerId}-map`;
    const toggle = document.createElement('button');
    toggle.className = 'btn btn-secondary location-map-toggle';
    toggle.type = 'button';
    toggle.textContent = 'Choose on Google Map';
    toggle.setAttribute('aria-controls', panelId);
    toggle.setAttribute('aria-expanded', 'false');
    inputRow.appendChild(toggle);

    const panel = document.createElement('div');
    panel.className = 'location-map-panel';
    panel.id = panelId;
    panel.hidden = true;

    const help = document.createElement('p');
    help.className = 'location-picker-help';
    help.textContent = 'Search Google Maps for a venue, or choose a point directly on the map.';
    panel.appendChild(help);

    const searchRow = document.createElement('div');
    searchRow.className = 'location-search-row';
    const searchLabel = document.createElement('label');
    searchLabel.className = 'location-search-label';
    searchLabel.htmlFor = searchId;
    searchLabel.textContent = 'Search Google Maps';
    const searchInput = document.createElement('input');
    searchInput.id = searchId;
    searchInput.type = 'search';
    searchInput.className = 'location-search-input';
    searchInput.placeholder = 'e.g. Kuala Lumpur Convention Centre';
    searchInput.autocomplete = 'off';
    const searchButton = document.createElement('button');
    searchButton.className = 'btn btn-secondary';
    searchButton.type = 'button';
    searchButton.textContent = 'Search';
    searchButton.setAttribute('aria-label', 'Search Google Maps locations');
    searchRow.append(searchInput, searchButton);
    panel.append(searchLabel, searchRow);

    const results = document.createElement('div');
    results.className = 'location-search-results';
    results.setAttribute('aria-live', 'polite');
    results.setAttribute('aria-label', 'Google Maps location search results');
    panel.appendChild(results);

    const status = document.createElement('p');
    status.className = 'location-picker-status';
    status.setAttribute('role', 'status');
    status.textContent = 'Search results will appear here. You can also click the Google Map to drop a pin.';
    panel.appendChild(status);

    const mapElement = document.createElement('div');
    mapElement.className = 'location-map';
    mapElement.id = mapId;
    mapElement.setAttribute('role', 'region');
    mapElement.setAttribute('aria-label', 'Google Maps location picker');
    panel.appendChild(mapElement);
    field.appendChild(panel);

    let map;
    let marker;
    let placesService;
    let geocoder;

    const setStatus = message => {
      status.textContent = message;
    };

    const setMarker = (location, zoom = 16) => {
      if (!marker) marker = new google.maps.Marker({ map, position: location });
      else marker.setPosition(location);
      map.setCenter(location);
      map.setZoom(zoom);
    };

    const placeLabel = place => {
      const label = place.formatted_address || place.name || '';
      return label.slice(0, 150);
    };

    function searchLocations() {
      const query = searchInput.value.trim();
      if (!query) {
        setStatus('Enter a venue or address to search.');
        return;
      }
      if (!apiKey) {
        const googleUrl = `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(query)}`;
        mapElement.innerHTML = `<iframe title="Google Maps search" width="100%" height="280" style="border:0" loading="lazy" allowfullscreen referrerpolicy="no-referrer-when-downgrade" src="https://maps.google.com/maps?q=${encodeURIComponent(query)}&output=embed&z=14"></iframe>`;
        results.replaceChildren();
        setStatus('Google Maps is shown below. API search is unavailable until TAEKWONDO_GOOGLE_MAPS_API_KEY is configured.');
        const openLink = document.createElement('a');
        openLink.className = 'location-search-result';
        openLink.href = googleUrl;
        openLink.target = '_blank';
        openLink.rel = 'noopener';
        openLink.textContent = 'Open this location in Google Maps';
        results.appendChild(openLink);
        return;
      }

      setStatus('Searching Google Maps...');
      placesService.textSearch({ query }, (matches, placeStatus) => {
        results.replaceChildren();
        if (placeStatus !== google.maps.places.PlacesServiceStatus.OK || !matches?.length) {
          setStatus('No places found. Try a nearby town or a different search.');
          return;
        }

        matches.slice(0, 5).forEach(place => {
          const resultButton = document.createElement('button');
          resultButton.className = 'location-search-result';
          resultButton.type = 'button';
          const resultTitle = document.createElement('span');
          resultTitle.className = 'location-search-result-title';
          resultTitle.textContent = place.name || place.formatted_address || 'Google Maps result';
          const resultDetail = document.createElement('small');
          resultDetail.className = 'location-search-result-detail';
          resultDetail.textContent = place.formatted_address || '';
          resultButton.append(resultTitle, resultDetail);
          resultButton.addEventListener('click', () => {
            if (place.geometry?.location) {
              input.value = placeLabel(place);
              setMarker(place.geometry.location);
              results.replaceChildren();
              setStatus(`Selected: ${input.value}`);
            } else {
              setStatus('That search result has no usable map coordinates.');
            }
          });
          results.appendChild(resultButton);
        });
        setStatus('Choose a Google Maps result to set the venue and map pin.');
      });
    }

    toggle.addEventListener('click', async () => {
      panel.hidden = !panel.hidden;
      const isOpen = !panel.hidden;
      toggle.setAttribute('aria-expanded', String(isOpen));
      toggle.textContent = isOpen ? 'Close Google Maps' : 'Choose on Google Map';
      if (!isOpen) return;

      searchInput.focus();
      if (!apiKey) {
        const fallbackQuery = searchInput.value.trim() || input.value.trim() || 'Malaysia';
        mapElement.innerHTML = `<iframe title="Google Maps location" width="100%" height="280" style="border:0" loading="lazy" allowfullscreen referrerpolicy="no-referrer-when-downgrade" src="https://maps.google.com/maps?q=${encodeURIComponent(fallbackQuery)}&output=embed&z=14"></iframe>`;
        setStatus('Google Maps fallback is active. Set TAEKWONDO_GOOGLE_MAPS_API_KEY to enable pin and place search.');
        return;
      }

      try {
        await loadGoogleMaps();
        if (!map) {
          map = new google.maps.Map(mapElement, {
            center: { lat: 4.2105, lng: 101.9758 },
            zoom: 6,
            mapTypeControl: false,
            streetViewControl: false
          });
          placesService = new google.maps.places.PlacesService(map);
          geocoder = new google.maps.Geocoder();
          map.addListener('click', event => {
            const location = event.latLng;
            setMarker(location);
            geocoder.geocode({ location }, (resultsForPoint, geocodeStatus) => {
              if (geocodeStatus === 'OK' && resultsForPoint?.[0]) {
                input.value = resultsForPoint[0].formatted_address.slice(0, 150);
                setStatus(`Selected: ${input.value}`);
              } else {
                input.value = `${location.lat().toFixed(6)}, ${location.lng().toFixed(6)}`;
                setStatus('Address lookup failed; the selected coordinates were entered instead.');
              }
            });
          });
        }
        google.maps.event.trigger(map, 'resize');
      } catch (error) {
        console.error('Unable to load Google Maps.', error);
        setStatus('Google Maps could not be loaded. You can still enter the location manually.');
      }
    });

    searchButton.addEventListener('click', searchLocations);
    searchInput.addEventListener('keydown', event => {
      if (event.key === 'Enter') {
        event.preventDefault();
        searchLocations();
      }
    });
  });
})();
