import * as Location from 'expo-location';
import * as SecureStore from 'expo-secure-store';
import * as TaskManager from 'expo-task-manager';
import * as ImagePicker from 'expo-image-picker';
import * as ImageManipulator from 'expo-image-manipulator';
import * as FileSystem from 'expo-file-system/legacy';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import { ActivityIndicator, AppState, Image, Keyboard, KeyboardAvoidingView, Modal, Linking, Platform, Pressable, ScrollView, StyleSheet, Text, TextInput, View } from 'react-native';
import Constants from 'expo-constants';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { DRIVER_API_KEY, DRIVER_LOCATION_TASK, DRIVER_TOKEN_KEY, LEGACY_DELIVERY_LOCATION_TASK } from '../delivery/locationTask';
import DeliveryMap from '../components/DeliveryMap';

const API_BASE = (process.env.EXPO_PUBLIC_API_BASE_URL?.trim() || getDevelopmentApi()).replace(/\/+$/, '');
const TABS = [{ label: 'Home', icon: '\u2302' }, { label: 'Deliveries', icon: '\u25A3' }, { label: 'History', icon: '\u25F7' }, { label: 'Wallet', icon: '\u20B1' }, { label: 'Profile', icon: '\u2659' }];
function getDevelopmentApi() {
  const apiPath = '/laundry-pias/api';
  if (Platform.OS === 'web') return 'http://' + (typeof window !== 'undefined' ? window.location.hostname : 'localhost') + apiPath;
  const hostUri = Constants.expoConfig?.hostUri || '';
  const host = hostUri.startsWith('[') ? hostUri.slice(1, hostUri.indexOf(']')) : hostUri.split(':')[0];
  return /^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/.test(host) ? 'http://' + host + apiPath : 'http://10.0.2.2' + apiPath;
}
async function get(key) { try { return Platform.OS === 'web' ? window.localStorage.getItem(key) : await SecureStore.getItemAsync(key); } catch { return null; } }
async function set(key, value) { if (Platform.OS === 'web') window.localStorage.setItem(key, value); else await SecureStore.setItemAsync(key, value); }
async function del(key) { if (Platform.OS === 'web') window.localStorage.removeItem(key); else await SecureStore.deleteItemAsync(key); }
async function request(endpoint, { method = 'GET', body, formData, token } = {}) {
  const headers = { Accept: 'application/json' };
  if (body !== undefined && !formData) headers['Content-Type'] = 'application/json';
  if (token) headers.Authorization = 'Bearer ' + token;
  const response = await fetch(API_BASE + '/' + endpoint, { method, headers, ...(formData ? { body: formData } : body !== undefined ? { body: JSON.stringify(body) } : {}) });
  const raw = await response.text();
  let data = {};
  try { data = raw ? JSON.parse(raw) : {}; } catch {}
  if (!response.ok || data.success !== true) {
    const detail = data.error || ('Server returned HTTP ' + response.status + ' for ' + endpoint + '.');
    throw Object.assign(new Error(detail), { status: response.status, endpoint });
  }
  return data;
}
const date = (value) => value ? new Date(String(value).replace(' ', 'T')).toLocaleString() : 'Not scheduled';
const money = (value) => '\u20B1' + Number(value || 0).toFixed(2);
const MAX_DELIVERY_PHOTO_BYTES = 7 * 1024 * 1024;

async function prepareDeliveryPhoto(asset) {
  const sourceWidth = Number(asset.width) || 1280;
  const attempts = [
    { width: 1280, compress: 0.72 },
    { width: 960, compress: 0.62 },
    { width: 720, compress: 0.52 },
  ];
  let lastSize = 0;
  for (const attempt of attempts) {
    const width = Math.min(sourceWidth, attempt.width);
    const result = await ImageManipulator.manipulateAsync(
      asset.uri,
      [{ resize: { width } }],
      { compress: attempt.compress, format: ImageManipulator.SaveFormat.JPEG }
    );
    const info = await FileSystem.getInfoAsync(result.uri);
    lastSize = Number(info.size) || 0;
    if (lastSize > 0 && lastSize <= MAX_DELIVERY_PHOTO_BYTES) return result;
    await FileSystem.deleteAsync(result.uri, { idempotent: true }).catch(() => {});
  }
  throw new Error(lastSize > 0
    ? 'This photo is still too large after compression. Please take a closer, simpler photo and try again.'
    : 'The prepared photo could not be read. Please retake it and try again.');
}

async function uploadDeliveryPhoto(uri, orderId, token) {
  let response;
  try {
    response = await FileSystem.uploadAsync(API_BASE + '/delivery_proof.php', uri, {
      httpMethod: 'POST',
      uploadType: FileSystem.FileSystemUploadType.MULTIPART,
      fieldName: 'image',
      mimeType: 'image/jpeg',
      headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
      parameters: { order_id: String(orderId) },
    });
  } catch (error) {
    throw new Error('Could not send the photo. Check your internet connection and try again.');
  }
  let data = {};
  try { data = response.body ? JSON.parse(response.body) : {}; } catch {}
  if (response.status < 200 || response.status >= 300 || data.success !== true) {
    const detail = data.error || (response.status === 413
      ? 'The photo is too large for the server. Please retake it and try again.'
      : 'The server could not save the photo (HTTP ' + response.status + '). Please try again.');
    throw Object.assign(new Error(detail), { status: response.status });
  }
  return data;
}

export default function DriverModeScreen() {
  const insets = useSafeAreaInsets();
  const authScrollRef = useRef(null);
  const authShouldScrollRef = useRef(false);
  const [token, setToken] = useState(null), [driver, setDriver] = useState(null), [deliveries, setDeliveries] = useState([]), [history, setHistory] = useState([]), [wallet, setWallet] = useState([]);
  const [remittances, setRemittances] = useState([]), [gcash, setGcash] = useState({}), [remitConfirm, setRemitConfirm] = useState(false), [gcashEntry, setGcashEntry] = useState(false), [gcashQrVisible, setGcashQrVisible] = useState(false), [gcashOrderId, setGcashOrderId] = useState(''), [gcashAmount, setGcashAmount] = useState(''), [gcashReference, setGcashReference] = useState('');
  const [identifier, setIdentifier] = useState(''), [password, setPassword] = useState(''), [showPassword, setShowPassword] = useState(false), [forgot, setForgot] = useState(false), [otpSent, setOtpSent] = useState(false), [resetEmail, setResetEmail] = useState(''), [code, setCode] = useState(''), [newPassword, setNewPassword] = useState(''), [resendSeconds, setResendSeconds] = useState(0);
  const [tab, setTab] = useState('Home'), [nameDraft, setNameDraft] = useState(''), [passwordDraft, setPasswordDraft] = useState(''), [photoDraft, setPhotoDraft] = useState(null);
  const [proofImages, setProofImages] = useState({});
  const [proofImageErrors, setProofImageErrors] = useState({});
  const [booting, setBooting] = useState(true), [busy, setBusy] = useState(false), [sharing, setSharing] = useState(false), [backgroundSharing, setBackgroundSharing] = useState(false), [error, setError] = useState(''), [message, setMessage] = useState('');
  const foregroundSubscription = useRef(null);
  useEffect(() => {
    if (Platform.OS === 'web') return undefined;
    const shown = Keyboard.addListener('keyboardDidShow', () => {
      if (authShouldScrollRef.current) requestAnimationFrame(() => authScrollRef.current?.scrollToEnd({ animated: true }));
    });
    const hidden = Keyboard.addListener('keyboardDidHide', () => { authShouldScrollRef.current = false; });
    return () => { shown.remove(); hidden.remove(); };
  }, []);
  useEffect(() => {
    if (resendSeconds <= 0) return undefined;
    const timer = setTimeout(() => setResendSeconds((seconds) => Math.max(0, seconds - 1)), 1000);
    return () => clearTimeout(timer);
  }, [resendSeconds]);
  const assigned = deliveries.filter((item) => item.assigned_to_me);
  const load = useCallback(async (activeToken) => { const data = await request('driver_deliveries.php', { token: activeToken }); setDeliveries(data.deliveries || []); setHistory(data.history || []); setWallet(data.wallet || []); setRemittances(data.remittances || []); setGcash(data.gcash || {}); return data; }, []);
  useEffect(() => {
    let active = true;
    (async () => {
      if (Platform.OS !== 'web') { await Location.stopLocationUpdatesAsync(LEGACY_DELIVERY_LOCATION_TASK).catch(() => {}); await SecureStore.deleteItemAsync('pias_delivery_driver_code').catch(() => {}); await SecureStore.deleteItemAsync('pias_delivery_api_base').catch(() => {}); }
      const saved = await get(DRIVER_TOKEN_KEY);
      if (saved) try { const me = await request('driver_me.php', { token: saved }); await load(saved); const running = Platform.OS !== 'web' && await Location.hasStartedLocationUpdatesAsync(DRIVER_LOCATION_TASK).catch(() => false); if (active) { setToken(saved); setDriver(me.driver); setNameDraft(me.driver.full_name || ''); setSharing(Boolean(running)); setBackgroundSharing(Boolean(running)); } } catch { await del(DRIVER_TOKEN_KEY); await del(DRIVER_API_KEY); }
      if (active) setBooting(false);
    })();
    return () => { active = false; foregroundSubscription.current?.remove(); };
  }, [load]);
  useEffect(() => {
    if (!token) return undefined;
    let alive = true;
    let refreshing = false;
    const refresh = () => {
      if (!alive || refreshing || AppState.currentState !== 'active') return;
      refreshing = true;
      load(token).catch((e) => { if (alive && e.status === 401) { setToken(null); setDriver(null); } }).finally(() => { refreshing = false; });
    };
    void refresh();
    const timer = setInterval(refresh, 5000);
    const foreground = AppState.addEventListener('change', (state) => { if (state === 'active') void refresh(); });
    return () => { alive = false; clearInterval(timer); foreground.remove(); };
  }, [load, token]);
  useEffect(() => {
    if (!token || (!message && !error)) return undefined;
    const timer = setTimeout(() => { setMessage(''); setError(''); }, 5000);
    return () => clearTimeout(timer);
  }, [error, message, token]);
  const signIn = async () => {
    if (!identifier.trim() || !password) return setError('Enter your username or email and password.');
    setBusy(true); setError('');
    try { const data = await request('driver_login.php', { method: 'POST', body: { identifier: identifier.trim(), password } }); await set(DRIVER_TOKEN_KEY, data.token); await set(DRIVER_API_KEY, API_BASE); setToken(data.token); setDriver(data.driver); setNameDraft(data.driver.full_name || ''); setPassword(''); await load(data.token); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const recover = async () => {
    setBusy(true); setError(''); setMessage('');
    try { if (!otpSent) { const data = await request('driver_request_password_reset.php', { method: 'POST', body: { email: resetEmail.trim() } }); setOtpSent(true); setResendSeconds(Number(data.resend_after || 30)); setMessage(data.message || 'If the email is registered, a one-time code has been sent.'); } else { await request('driver_reset_password.php', { method: 'POST', body: { email: resetEmail.trim(), code, new_password: newPassword } }); setForgot(false); setOtpSent(false); setCode(''); setNewPassword(''); setResendSeconds(0); setMessage('Password reset. You can sign in now.'); } }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const resendResetCode = async () => {
    if (busy || resendSeconds > 0) return;
    setBusy(true); setError(''); setMessage('');
    try { const data = await request('driver_request_password_reset.php', { method: 'POST', body: { email: resetEmail.trim() } }); setResendSeconds(Number(data.resend_after || 30)); setMessage(data.message || 'If the email is registered, a one-time code has been sent.'); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const updateOrder = async (item, action) => { setBusy(true); setError(''); try { const data = await request('driver_order_action.php', { method: 'POST', token, body: { order_id: item.id, action } }); setMessage(data.message); await load(token); } catch (e) { setError(e.message); } finally { setBusy(false); } };
  const captureDeliveryProof = async (item) => {
    setBusy(true); setError(''); setMessage('');
    let image = null;
    let uploaded = false;
    try {
      const permission = await ImagePicker.requestCameraPermissionsAsync();
      if (permission.status !== 'granted') throw new Error('Allow camera access to take a delivery photo.');
      const result = await ImagePicker.launchCameraAsync({ mediaTypes: ['images'], allowsEditing: false, quality: 0.8 });
      if (result.canceled) return;
      image = await prepareDeliveryPhoto(result.assets[0]);
      const data = await uploadDeliveryPhoto(image.uri, item.id, token);
      uploaded = true;
      setProofImages((current) => ({ ...current, [item.id]: image.uri }));
      setProofImageErrors((current) => ({ ...current, [item.id]: false }));
      setMessage(data.message);
      try { await load(token); }
      catch (refreshError) { setError('Photo saved, but deliveries could not refresh: ' + (refreshError.message || 'Try refreshing the screen.')); }
    } catch (e) { if (image?.uri && !uploaded) await FileSystem.deleteAsync(image.uri, { idempotent: true }).catch(() => {}); setError('Photo upload failed: ' + (e.message || 'Check your connection and try again.')); }
    finally { setBusy(false); }
  };
  const payableDeliveries = deliveries.filter((item) => ['ready_for_pickup', 'out_for_delivery'].includes(item.status) && Number(item.balance_due) > 0.009);
  const selectedGcashOrderId = gcashOrderId || String(payableDeliveries[0]?.id || '');
  const selectedGcashOrder = payableDeliveries.find((item) => String(item.id) === selectedGcashOrderId) || payableDeliveries[0];
  const recordGcashPayment = async () => {
    if (!selectedGcashOrder || !gcashAmount.trim() || !gcashReference.trim()) return setError('Select a delivery and enter the GCash amount and reference number.');
    setBusy(true); setError(''); setMessage('');
    try { const data = await request('driver_gcash_payment.php', { method: 'POST', token, body: { order_id: selectedGcashOrder.id, amount: gcashAmount.trim(), reference_number: gcashReference.trim() } }); setMessage(data.message); setGcashEntry(false); setGcashAmount(''); setGcashReference(''); await load(token); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const remitWallet = async () => {
    setBusy(true); setError(''); setMessage('');
    try { const data = await request('driver_remit.php', { method: 'POST', token, body: {} }); setMessage(data.message); setRemitConfirm(false); await load(token); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  };
  const sendLocation = async (activeToken, location) => request('driver_tracking.php', { method: 'POST', token: activeToken, body: { action: 'update', latitude: location.coords.latitude, longitude: location.coords.longitude, accuracy: location.coords.accuracy, heading: location.coords.heading, speed: location.coords.speed } });
  const startSharing = async () => {
    if (Platform.OS === 'web') return setError('Open the standalone Android or iPhone app to share live location.');
    if (!assigned.some((item) => item.status === 'out_for_delivery')) return setError('No active En Route delivery is assigned to you.');
    setBusy(true); setError('');
    try {
      const fg = await Location.requestForegroundPermissionsAsync(); if (fg.status !== 'granted') throw new Error('Allow location access while using the app.');
      const allowBg = (await Location.requestBackgroundPermissionsAsync()).status === 'granted';
      await sendLocation(token, await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.Balanced }));
      if (allowBg && await TaskManager.isAvailableAsync().catch(() => false)) {
        await Location.startLocationUpdatesAsync(DRIVER_LOCATION_TASK, { accuracy: Location.Accuracy.Balanced, timeInterval: 10000, distanceInterval: 15, pausesUpdatesAutomatically: false, foregroundService: { notificationTitle: 'Pia delivery tracking is active', notificationBody: 'Sharing your location during an active delivery', notificationColor: '#58265f', killServiceOnDestroy: false } }); setBackgroundSharing(true);
      } else { foregroundSubscription.current = await Location.watchPositionAsync({ accuracy: Location.Accuracy.Balanced, timeInterval: 10000, distanceInterval: 15 }, (loc) => sendLocation(token, loc).catch((e) => setError(e.message))); setBackgroundSharing(false); }
      setSharing(true); setMessage('En Route: your location is visible to the customer for this active delivery.');
    } catch (e) { setError(e.message || 'Could not start location sharing.'); } finally { setBusy(false); }
  };
  const stopSharing = async () => { setBusy(true); await request('driver_tracking.php', { method: 'POST', token, body: { action: 'stop' } }).catch(() => {}); if (Platform.OS !== 'web') await Location.stopLocationUpdatesAsync(DRIVER_LOCATION_TASK).catch(() => {}); foregroundSubscription.current?.remove(); foregroundSubscription.current = null; setSharing(false); setBackgroundSharing(false); setBusy(false); };
  const signOut = async () => { setBusy(true); if (sharing) await stopSharing(); await request('driver_logout.php', { method: 'POST', token, body: {} }).catch(() => {}); await del(DRIVER_TOKEN_KEY); await del(DRIVER_API_KEY); setToken(null); setDriver(null); setDeliveries([]); setHistory([]); setWallet([]); setRemittances([]); setGcash({}); setBusy(false); };
  const pickPhoto = async () => { const permission = await ImagePicker.requestMediaLibraryPermissionsAsync(); if (permission.status !== 'granted') return setError('Allow photo access to choose a profile picture.'); const result = await ImagePicker.launchImageLibraryAsync({ mediaTypes: ['images'], allowsEditing: true, aspect: [1, 1], quality: 0.8 }); if (!result.canceled) { const image = await ImageManipulator.manipulateAsync(result.assets[0].uri, [{ resize: { width: 640, height: 640 } }], { compress: 0.75, format: ImageManipulator.SaveFormat.JPEG, base64: true }); setPhotoDraft('data:image/jpeg;base64,' + image.base64); } };
  const saveProfile = async () => { setBusy(true); setError(''); try { const data = await request('driver_profile.php', { method: 'POST', token, body: { full_name: nameDraft.trim(), ...(passwordDraft ? { new_password: passwordDraft } : {}), ...(photoDraft ? { profile_photo: photoDraft } : {}) } }); setDriver(data.driver); setNameDraft(data.driver.full_name || ''); setPasswordDraft(''); setPhotoDraft(null); setMessage('Profile updated.'); } catch (e) { setError(e.message); } finally { setBusy(false); } };
  if (booting) return <View style={styles.screen}><ActivityIndicator color="#c589d6" size="large" /></View>;
  if (!driver) return <KeyboardAvoidingView style={styles.screen} behavior={Platform.OS === 'ios' ? 'padding' : 'height'} keyboardVerticalOffset={insets.top}><ScrollView ref={authScrollRef} contentContainerStyle={styles.authWrap} keyboardShouldPersistTaps="handled" keyboardDismissMode="on-drag"><View style={styles.brand}><Text style={styles.brandIcon}>{String.fromCodePoint(0x1F9FA)}</Text><Text style={styles.title}>Pia&apos;s Laundry Driver</Text><Text style={styles.muted}>Standalone driver account</Text></View><View style={[styles.card, styles.authCard]}><Text style={styles.cardTitle}>{forgot ? 'Reset password' : 'Driver sign in'}</Text>{error ? <Text style={styles.error}>{error}</Text> : null}{message ? <Text style={styles.notice}>{message}</Text> : null}{forgot ? <><Text style={styles.label}>Account email</Text><TextInput value={resetEmail} onChangeText={(value) => setResetEmail(value.replace(/\s/g, ""))} autoCapitalize="none" keyboardType="email-address" style={styles.input} placeholder="driver@example.com" />{otpSent ? <><Text style={styles.label}>Email code</Text><TextInput value={code} onChangeText={setCode} keyboardType="number-pad" style={styles.input} placeholder="6-digit code"/><Text style={styles.label}>New password</Text><TextInput onFocus={() => { authShouldScrollRef.current = true; }} value={newPassword} onChangeText={(value) => setNewPassword(value.replace(/\s/g, ""))} secureTextEntry style={styles.input} placeholder="At least 10 characters" /></> : null}<Pressable disabled={busy} onPress={recover} style={styles.primary}><Text style={styles.primaryText}>{busy ? 'Please wait...' : otpSent ? 'Reset password' : 'Send email code'}</Text></Pressable>{otpSent ? <Pressable disabled={busy || resendSeconds > 0} onPress={resendResetCode}><Text style={[styles.link, (busy || resendSeconds > 0) && styles.disabledLink]}>{resendSeconds > 0 ? "Didn't Get a Code? Resend in " + resendSeconds + 's' : "Didn't Get a Code?"}</Text></Pressable> : null}<Pressable onPress={() => { setForgot(false); setError(''); setMessage(''); }}><Text style={styles.link}>Back to sign in</Text></Pressable></> : <><Text style={styles.label}>Username or email</Text><TextInput value={identifier} onChangeText={(v) => setIdentifier(v.replace(/\s/g, ''))} autoCapitalize="none" autoCorrect={false} style={styles.input} placeholder="Username or email"/><Text style={styles.label}>Password</Text><View style={styles.passwordInputWrap}><TextInput value={password} onChangeText={(v) => setPassword(v.replace(/\s/g, ''))} onFocus={() => { authShouldScrollRef.current = true; }} returnKeyType="done" secureTextEntry={!showPassword} style={[styles.input, styles.passwordInput]} placeholder="Password"/><Pressable accessibilityRole="button" accessibilityLabel={showPassword ? 'Hide password' : 'Show password'} onPress={() => setShowPassword((visible) => !visible)} hitSlop={8} style={styles.passwordToggle}><Text style={styles.passwordToggleText}>{showPassword ? 'Hide' : 'Show'}</Text></Pressable></View><Pressable disabled={busy} onPress={signIn} style={styles.primary}><Text style={styles.primaryText}>{busy ? 'Signing in...' : 'Sign in'}</Text></Pressable><Pressable onPress={() => { setForgot(true); setError(''); setMessage(''); }}><Text style={styles.link}>Forgot password?</Text></Pressable></>}</View></ScrollView></KeyboardAvoidingView>;
  const totals = { cash: wallet.filter((p) => p.payment_method === 'cash').reduce((a, p) => a + Number(p.amount), 0), gcash: wallet.filter((p) => p.payment_method === 'gcash').reduce((a, p) => a + Number(p.amount), 0) };
  const qrImageUrl = gcash.qr_path ? API_BASE.substring(0, API_BASE.lastIndexOf('/api')) + '/' + gcash.qr_path : null;
  const card = (item, old = false) => <View key={item.id} style={styles.item}><Text style={styles.ticket}>{item.ticket_number}</Text><Text style={styles.itemTitle}>{item.customer_name || 'Customer'}</Text><Text style={styles.muted}>{date(item.expected_delivery || item.updated_at)}</Text><Text style={styles.body}>{item.delivery_address || item.pickup_address || 'Address not available'}</Text>{item.delivery_latitude != null && item.delivery_longitude != null ? <DeliveryMap location={item.customer_location || { latitude: item.delivery_latitude, longitude: item.delivery_longitude }} routeFrom={item.driver_location} label='Customer pin' apiBase={API_BASE} token={token} /> : null}{item.customer_phone ? <Pressable onPress={() => Linking.openURL('tel:' + item.customer_phone)}><Text style={styles.link}>Call {item.customer_phone}</Text></Pressable> : null}<Text style={styles.pill}>{old ? 'DELIVERED' : item.status === 'confirmed' ? 'PICK UP FROM CUSTOMER' : item.status === 'ready_for_pickup' ? 'READY TO DELIVER' : 'EN ROUTE'}</Text>{!old && item.status === 'confirmed' ? <Pressable disabled={busy} onPress={() => updateOrder(item, 'collect')} style={styles.primary}><Text style={styles.primaryText}>Confirm pickup</Text></Pressable> : null}{!old && item.status === 'out_for_delivery' ? <><Pressable onPress={startSharing} style={styles.primary}><Text style={styles.primaryText}>{sharing ? 'Location sharing active' : 'Start En Route tracking'}</Text></Pressable>{proofImages[item.id] ? <Image source={{ uri: proofImages[item.id] }} style={{ width: 180, height: 140, borderRadius: 12, alignSelf: 'center' }} resizeMode='cover' /> : item.delivery_proof ? <Image source={{ uri: API_BASE + '/delivery_proof.php?order_id=' + item.id, headers: { Authorization: 'Bearer ' + token } }} onError={() => setProofImageErrors((current) => ({ ...current, [item.id]: true }))} style={{ width: 180, height: 140, borderRadius: 12, alignSelf: 'center' }} resizeMode='cover' /> : null}<Pressable disabled={busy} onPress={() => captureDeliveryProof(item)} style={styles.primary}><Text style={styles.primaryText}>{busy ? 'Saving photo...' : (proofImages[item.id] || item.delivery_proof) ? 'Retake delivery photo' : 'Take delivery photo'}</Text></Pressable><Pressable disabled={busy || !(proofImages[item.id] || item.delivery_proof)} onPress={() => updateOrder(item, 'deliver')} style={[styles.green, !(proofImages[item.id] || item.delivery_proof) && styles.disabledButton]}><Text style={styles.primaryText}>Confirm delivered</Text></Pressable></> : null}{old ? <View style={{ marginTop: 10, gap: 8 }}><Text style={styles.itemTitle}>Proof of delivery</Text>{proofImages[item.id] ? <Image source={{ uri: proofImages[item.id] }} style={{ width: '100%', height: 200, borderRadius: 12 }} resizeMode='cover' /> : item.delivery_proof ? <Image source={{ uri: API_BASE + '/delivery_proof.php?order_id=' + item.id, headers: { Authorization: 'Bearer ' + token } }} onError={() => setProofImageErrors((current) => ({ ...current, [item.id]: true }))} style={{ width: '100%', height: 200, borderRadius: 12 }} resizeMode='cover' /> : <Text style={styles.muted}>No photo is saved for this delivery yet.</Text>}{proofImageErrors[item.id] ? <Text style={styles.muted}>The saved photo is missing from the server. Upload it again.</Text> : null}<Pressable disabled={busy} onPress={() => captureDeliveryProof(item)} style={styles.primary}><Text style={styles.primaryText}>{busy ? 'Saving photo...' : item.delivery_proof ? 'Replace delivery photo' : 'Add delivery photo'}</Text></Pressable></View> : null}</View>;
  return <View style={styles.screen}><View style={styles.top}><View><Text style={styles.title}>Delivery driver</Text><Text style={styles.muted}>Hi, {driver.full_name || driver.name}</Text></View></View>{error ? <Text style={styles.error}>{error}</Text> : null}{message ? <Text style={styles.notice}>{message}</Text> : null}<ScrollView contentContainerStyle={styles.content}>
    {tab === 'Home' ? <View style={styles.card}><Text style={styles.cardTitle}>Good day, {driver.full_name || driver.name}</Text><Text style={styles.body}>Your delivery overview</Text><View style={styles.stats}><View style={styles.stat}><Text style={styles.metric}>{assigned.length}</Text><Text style={styles.muted}>Active deliveries</Text></View><View style={styles.stat}><Text style={styles.metric}>{history.length}</Text><Text style={styles.muted}>Delivered</Text></View><View style={styles.stat}><Text style={styles.metric}>{money(totals.cash + totals.gcash)}</Text><Text style={styles.muted}>Payments handled</Text></View></View>{assigned.slice(0, 3).map((x) => card(x))}</View> : null}
    {tab === 'Deliveries' ? <View style={styles.card}><Text style={styles.cardTitle}>Deliveries</Text><Text style={styles.body}>Jobs assigned to your driver account.</Text>{assigned.length ? assigned.map((x) => card(x)) : <Text style={styles.muted}>No pending deliveries.</Text>}{sharing ? <View style={styles.item}><Text style={styles.itemTitle}>{backgroundSharing ? 'Background location is active' : 'Live location is active'}</Text><Text style={styles.body}>Customers can see your location during this delivery.</Text><Pressable onPress={stopSharing} style={styles.danger}><Text style={styles.primaryText}>Stop sharing</Text></Pressable></View> : null}</View> : null}
    {tab === 'History' ? <View style={styles.card}><Text style={styles.cardTitle}>Delivery history</Text>{history.length ? history.map((x) => card(x, true)) : <Text style={styles.muted}>No completed deliveries yet.</Text>}</View> : null}
    {tab === 'Wallet' ? <View style={styles.card}>
      <Text style={styles.cardTitle}>Wallet</Text>
      <Text style={styles.body}>Customer payments recorded for your assigned deliveries.</Text>
      {gcash.configured ? <View style={styles.item}>
        <Text style={styles.itemTitle}>Admin GCash</Text>
        <Text style={styles.body}>{gcash.account_name || 'Account name'} | {gcash.number || 'GCash number'}</Text>
        {qrImageUrl ? <><Pressable accessibilityRole="button" accessibilityLabel="View GCash QR code full screen" onPress={() => setGcashQrVisible(true)}><Image source={{ uri: qrImageUrl }} accessibilityLabel="Admin GCash QR code" resizeMode="contain" style={{ width: 220, height: 220, alignSelf: 'center', backgroundColor: '#fff', borderRadius: 12 }} /></Pressable><Text style={styles.muted}>Tap the QR code to view it full screen for scanning.</Text></> : <Text style={styles.muted}>The admin has not uploaded a GCash QR image yet.</Text>}
        <Pressable disabled={busy} onPress={() => { setGcashOrderId(String(payableDeliveries[0]?.id || '')); setGcashAmount(payableDeliveries[0] ? Number(payableDeliveries[0].balance_due).toFixed(2) : ''); setGcashReference(''); setGcashEntry(true); setError(''); }} style={[styles.primary, busy && styles.disabledButton]}><Text style={styles.primaryText}>Enter GCash payment</Text></Pressable>
      </View> : <Text style={styles.muted}>Admin GCash details are not set up yet. Ask the administrator to add an account and QR in Settings.</Text>}
      <Modal visible={gcashQrVisible} animationType="fade" presentationStyle="fullScreen" onRequestClose={() => setGcashQrVisible(false)}>
        <View style={styles.qrModal}>
          <View style={styles.qrModalHeader}>
            <Text style={styles.qrModalTitle}>Admin GCash QR</Text>
            <Pressable accessibilityRole="button" accessibilityLabel="Close QR code" onPress={() => setGcashQrVisible(false)} style={styles.qrModalClose}><Text style={styles.qrModalCloseText}>Close</Text></Pressable>
          </View>
          <Text style={styles.qrModalAccount}>{gcash.account_name || 'Account name'} | {gcash.number || 'GCash number'}</Text>
          {qrImageUrl ? <Image source={{ uri: qrImageUrl }} accessibilityLabel="Admin GCash QR code full screen" resizeMode="contain" style={styles.qrFullscreenImage} /> : null}
          <Text style={styles.qrModalHint}>Scan this QR code with your GCash app.</Text>
        </View>
      </Modal>
      <Pressable accessibilityRole="button" disabled={busy || wallet.length === 0} onPress={() => setRemitConfirm(true)} style={[styles.remitButton, (busy || wallet.length === 0) && styles.disabledButton]}><Text style={styles.primaryText}>Remit cash and GCash</Text></Pressable>
      {remitConfirm ? <View style={styles.remitConfirm}><Text style={styles.itemTitle}>Confirm remittance to admin?</Text><Text style={styles.body}>Cash: {money(totals.cash)} | GCash: {money(totals.gcash)} | Total: {money(totals.cash + totals.gcash)}</Text><Text style={styles.muted}>This saves a remittance record and clears these amounts from your wallet.</Text><View style={styles.remitActions}><Pressable disabled={busy} onPress={() => setRemitConfirm(false)} style={styles.secondary}><Text style={styles.secondaryText}>Cancel</Text></Pressable><Pressable disabled={busy || wallet.length === 0} onPress={remitWallet} style={styles.danger}><Text style={styles.primaryText}>{busy ? 'Saving...' : 'Confirm remit'}</Text></Pressable></View></View> : null}
      <View style={styles.stats}><View style={styles.stat}><Text style={styles.metric}>{money(totals.gcash)}</Text><Text style={styles.muted}>GCash</Text></View><View style={styles.stat}><Text style={styles.metric}>{money(totals.cash)}</Text><Text style={styles.muted}>Cash on hand</Text></View></View>
      {wallet.length ? wallet.map((p) => <View key={p.id} style={styles.item}><Text style={styles.ticket}>{p.order_number}</Text><Text style={styles.itemTitle}>{p.payment_method === 'gcash' ? 'GCash' : 'Cash on hand'} - {money(p.amount)}</Text>{p.reference_number ? <Text style={styles.muted}>Ref: {p.reference_number}</Text> : null}<Text style={styles.muted}>{date(p.paid_at)}</Text></View>) : <Text style={styles.muted}>No payments waiting for remittance.</Text>}
      {remittances.length ? <><Text style={styles.cardTitle}>Recent remittances</Text>{remittances.map((item) => <View key={item.id} style={styles.item}><Text style={styles.itemTitle}>Cash {money(item.cash_total)} | GCash {money(item.gcash_total)}</Text><Text style={styles.muted}>{item.payment_count} payments | {date(item.remitted_at)}</Text></View>)}</> : null}
    </View> : null}
    {tab === 'Profile' ? <View style={styles.card}><Text style={styles.cardTitle}>Profile</Text><Pressable onPress={pickPhoto} style={styles.avatarWrap}>{photoDraft || driver.profile_photo ? <Image source={{ uri: photoDraft || driver.profile_photo }} style={styles.avatar} /> : <Text style={styles.avatarFallback}>{'\uFF0B'}</Text>}</Pressable><Pressable onPress={pickPhoto}><Text style={styles.link}>Change profile photo</Text></Pressable><Text style={styles.label}>Name</Text><TextInput value={nameDraft} onChangeText={setNameDraft} style={styles.input}/><Text style={styles.label}>Username (fixed)</Text><Text style={styles.locked}>{driver.username}</Text><Text style={styles.label}>Email (fixed; managed by shop staff)</Text><Text style={styles.locked}>{driver.email || 'Ask shop staff to add a recovery email.'}</Text><Text style={styles.label}>New password (optional)</Text><TextInput value={passwordDraft} onChangeText={(value) => setPasswordDraft(value.replace(/\s/g, ""))} secureTextEntry style={styles.input} placeholder="Leave empty to keep current"/><Pressable disabled={busy} onPress={saveProfile} style={styles.primary}><Text style={styles.primaryText}>Save profile</Text></Pressable><Pressable disabled={busy} onPress={signOut} style={styles.signOut}><Text style={styles.signOutText}>Sign out</Text></Pressable></View> : null}
    </ScrollView><Modal visible={gcashEntry} transparent animationType="slide" onRequestClose={() => setGcashEntry(false)}>
      <View style={[styles.gcashModalOverlay, { paddingTop: Math.max(insets.top, 16), paddingBottom: Math.max(insets.bottom, 16) }]}>
        <View style={styles.gcashModal}>
          <View style={styles.gcashModalHeader}><Text style={styles.cardTitle}>Enter GCash payment</Text><Pressable accessibilityRole="button" accessibilityLabel="Close GCash payment form" onPress={() => setGcashEntry(false)} style={styles.qrModalClose}><Text style={styles.qrModalCloseText}>Close</Text></Pressable></View>
          <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={styles.gcashModalContent}>
            {error ? <Text style={styles.error}>{error}</Text> : null}
            {payableDeliveries.length ? <><Text style={styles.body}>Choose the delivery that was paid through GCash.</Text>
              {payableDeliveries.map((item) => <Pressable key={item.id} onPress={() => { setGcashOrderId(String(item.id)); setGcashAmount(Number(item.balance_due).toFixed(2)); }} style={[styles.item, String(item.id) === selectedGcashOrderId && styles.remitSelected]}><Text style={styles.ticket}>{item.ticket_number}</Text><Text style={styles.muted}>Balance due: {money(item.balance_due)}</Text></Pressable>)}
              <Text style={styles.label}>Amount received</Text><TextInput value={gcashAmount} onChangeText={setGcashAmount} keyboardType="decimal-pad" style={styles.input} placeholder="0.00" />
              <Text style={styles.label}>GCash reference number</Text><TextInput value={gcashReference} onChangeText={setGcashReference} autoCapitalize="characters" style={styles.input} placeholder="Enter the reference from GCash" />
              <Pressable disabled={busy} onPress={recordGcashPayment} style={[styles.primary, busy && styles.disabledButton]}><Text style={styles.primaryText}>{busy ? 'Saving...' : 'Save GCash payment'}</Text></Pressable>
            </> : <><Text style={styles.itemTitle}>No payable delivery yet</Text><Text style={styles.body}>GCash can be recorded after an assigned delivery is ready for pickup or out for delivery, and still has a balance due.</Text></>}
          </ScrollView>
        </View>
      </View>
    </Modal><View style={[styles.nav, { paddingBottom: Math.max(insets.bottom, 8) }]}>{TABS.map((item) => <Pressable key={item.label} accessibilityRole="tab" accessibilityState={{ selected: tab === item.label }} accessibilityLabel={item.label + ' tab'} onPress={() => setTab(item.label)} style={[styles.navItem, tab === item.label && styles.navActive]}><Text style={[styles.navIcon, tab === item.label && styles.navTextActive]}>{item.icon}</Text><Text style={[styles.navText, tab === item.label && styles.navTextActive]}>{item.label}</Text></Pressable>)}</View></View>;
}
const styles = StyleSheet.create({ screen:{flex:1,backgroundColor:'#18131a'},authWrap:{flexGrow:1,justifyContent:'center',padding:22},brand:{alignItems:'center',marginBottom:22},brandIcon:{fontSize:38},content:{padding:16,paddingBottom:30,gap:14},top:{padding:18,paddingTop:28,backgroundColor:'#251e28',flexDirection:'row',justifyContent:'space-between',alignItems:'center'},title:{fontSize:23,fontWeight:'900',color:'#fffaf2'},muted:{color:'#807482',fontSize:13,marginTop:4},body:{color:'#514653',fontSize:14,lineHeight:21,marginTop:8},card:{backgroundColor:'#fffaf2',borderRadius:20,padding:18,gap:12,borderWidth:1,borderColor:'#e4d8e8'},authCard:{width:'100%',maxWidth:520,alignSelf:'center'},cardTitle:{fontSize:20,fontWeight:'900',color:'#58265f'},label:{color:'#514653',fontWeight:'700',fontSize:13,marginTop:4},input:{minHeight:48,borderWidth:1,borderColor:'#d5c8d8',borderRadius:12,paddingHorizontal:13,backgroundColor:'#fffdf9',color:'#201820',fontSize:15},passwordInputWrap:{position:'relative',justifyContent:'center'},passwordInput:{paddingRight:68},passwordToggle:{position:'absolute',right:12,top:0,bottom:0,justifyContent:'center',paddingHorizontal:4},passwordToggleText:{color:'#58265f',fontWeight:'800',fontSize:14},primary:{minHeight:48,borderRadius:13,backgroundColor:'#58265f',alignItems:'center',justifyContent:'center',padding:12,marginTop:5},green:{minHeight:46,borderRadius:13,backgroundColor:'#40513b',alignItems:'center',justifyContent:'center',padding:12,marginTop:8},danger:{minHeight:44,borderRadius:12,backgroundColor:'#a43e4a',alignItems:'center',justifyContent:'center',padding:10,marginTop:8},primaryText:{color:'#fff',fontWeight:'800',textAlign:'center'},link:{color:'#58265f',fontWeight:'800',paddingVertical:8},disabledLink:{color:'#9b8ea1'},signOut:{minHeight:46,borderRadius:13,borderWidth:1,borderColor:'#a43e4a',alignItems:'center',justifyContent:'center',padding:12,marginTop:16},signOutText:{color:'#a43e4a',fontWeight:'800',textAlign:'center'},error:{backgroundColor:'#fbe6e8',color:'#7d1d2b',padding:12,marginHorizontal:16,borderRadius:10},notice:{backgroundColor:'#e3f0e5',color:'#314e39',padding:12,marginHorizontal:16,borderRadius:10},item:{backgroundColor:'#f4edf5',borderRadius:14,padding:14,marginTop:8},ticket:{color:'#58265f',fontWeight:'900',fontSize:15},itemTitle:{fontWeight:'800',fontSize:16,color:'#201820',marginTop:6},pill:{alignSelf:'flex-start',borderRadius:20,backgroundColor:'#eadcef',color:'#58265f',fontWeight:'900',fontSize:10,paddingHorizontal:10,paddingVertical:7,marginTop:6},stats:{flexDirection:'row',gap:8,flexWrap:'wrap'},stat:{flexGrow:1,minWidth:95,backgroundColor:'#f4edf5',padding:12,borderRadius:12},metric:{fontSize:18,fontWeight:'900',color:'#58265f'},nav:{flexDirection:'row',backgroundColor:'#fffaf2',paddingHorizontal:5,paddingVertical:8,borderTopWidth:1,borderColor:'#e4d8e8'},navItem:{flex:1,alignItems:'center',justifyContent:'center',minHeight:58,paddingVertical:7,borderRadius:11},navActive:{backgroundColor:'#58265f'},navIcon:{fontSize:17,lineHeight:21,fontWeight:'800',color:'#746979'},navText:{fontSize:11,fontWeight:'700',color:'#746979'},navTextActive:{color:'#fff'},avatarWrap:{alignSelf:'center',width:88,height:88,borderRadius:44,backgroundColor:'#f0e4f2',alignItems:'center',justifyContent:'center'},avatar:{width:88,height:88,borderRadius:44},avatarFallback:{fontSize:36,color:'#58265f'},qrModal:{flex:1,backgroundColor:'#18131a',padding:22,justifyContent:'center',gap:18},qrModalHeader:{flexDirection:'row',alignItems:'center',justifyContent:'space-between'},qrModalTitle:{fontSize:21,fontWeight:'900',color:'#fffaf2'},qrModalClose:{minHeight:42,paddingHorizontal:15,borderRadius:12,alignItems:'center',justifyContent:'center',backgroundColor:'#58265f'},qrModalCloseText:{color:'#fff',fontWeight:'800'},qrModalAccount:{color:'#fffaf2',fontSize:15,textAlign:'center'},qrFullscreenImage:{width:'100%',height:'68%',backgroundColor:'#fff',borderRadius:18},qrModalHint:{color:'#fffaf2',textAlign:'center',fontSize:14},remitButton:{minHeight:46,borderRadius:13,backgroundColor:"#7b3c84",alignItems:"center",justifyContent:"center",padding:12,marginTop:12},remitConfirm:{backgroundColor:"#f4edf5",borderRadius:14,padding:14,gap:8},remitActions:{flexDirection:"row",gap:8},remitSelected:{borderWidth:2,borderColor:"#7b3c84"},disabledButton:{opacity:0.5},secondary:{flex:1,minHeight:44,borderRadius:12,borderWidth:1,borderColor:"#d5c8d8",alignItems:"center",justifyContent:"center",padding:10},secondaryText:{color:"#58265f",fontWeight:"800",textAlign:"center"},locked:{backgroundColor:'#f4edf5',borderRadius:10,padding:13,color:'#746979'},gcashModalOverlay:{flex:1,justifyContent:'center',backgroundColor:'rgba(24,19,26,0.72)',paddingHorizontal:18},gcashModal:{maxHeight:'90%',width:'100%',maxWidth:520,alignSelf:'center',backgroundColor:'#fffaf2',borderRadius:20,padding:18,gap:12,borderWidth:1,borderColor:'#e4d8e8'},gcashModalHeader:{flexDirection:'row',alignItems:'center',justifyContent:'space-between',gap:12},gcashModalContent:{paddingBottom:8,gap:8} });
