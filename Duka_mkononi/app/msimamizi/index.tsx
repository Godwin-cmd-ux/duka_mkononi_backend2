import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import * as ImagePicker from 'expo-image-picker';
import * as Location from 'expo-location';
import { useRouter } from 'expo-router';
import React, { useEffect, useState, useMemo } from 'react';
import {
    Alert,
    Modal,
    RefreshControl,
    ScrollView,
    StyleSheet,
    Text,
    TextInput,
    TouchableOpacity,
    View
} from 'react-native';
import SmartCartLoader from '../../components/SmartCartLoader';
import { SafeAreaView } from 'react-native-safe-area-context';
import ZoomableImage from '../../components/zoomable-image';
import { useLang } from '../../context/LanguageContext';
import { useSession } from '../../context/SessionContext';
import { uploadToCloudinary } from '../../utils/cloudinary';
import { reverseGeocode } from '../../utils/location';
import { getCache, setCache } from '../../db/cache';
import { registerLive } from '../../lib/syncer';
import { fetchWithTimeout, requireNetwork } from '../../lib/network';

// ✅ KUBADILISHWA: Tumia ngrok URL mpya
import { API_BASE_URL } from '../../constants/api';
import { useTheme, ThemeColors } from '../../lib/theme';

// Aina zinazoruhusiwa za biashara (normalized keys — the same list as the
// AI-import page and the Laravel BUSINESS_TYPES, so the stored value stays
// consistent across web and mobile).
const BIZ_TYPES = [
  'spare_parts', 'motorcycle_spares', 'pharmacy', 'supermarket', 'clothing', 'electronics',
  'restaurant', 'hardware', 'cosmetics', 'perfume', 'mobile_accessories',
  'furniture', 'stationery', 'agriculture', 'construction_materials',
  'beauty_salon', 'barbershop', 'auto_repair', 'phone_shop', 'computer_shop',
  'general_retail', 'wholesale', 'other',
];

// The old shared 'admin:users' key is written by other msimamizi screens with
// different shapes (seller+admin arrays, or the raw { users, stats } envelope
// from background sync). Reading it here surfaced admins and other roles under
// "Wauzaji". The sellers list keeps its own key and always re-applies the
// seller rule to both the cached and the freshly fetched payload.
type RegistrationScore = {
  completeness: number;
  missing: string[];
  missing_labels: { id: string; label: string; severity: string }[];
  requirements: { id: string; label: string; status: string; severity: string }[];
};

const SELLERS_CACHE_KEY = 'admin:sellers';

const pickSellers = (rows: any): any[] =>
  (Array.isArray(rows) ? rows : []).filter(
    (user: any) => user && user.role === 'seller' && user.status !== 'deleted'
  );

export default function MsimamiziHomeScreen() {
  const { colors: tc } = useTheme();
  const styles = useMemo(() => makeStyles(tc), [tc]);
  const { t, lang } = useLang();
  const router = useRouter();
  const { signOut } = useSession();
  const [userData, setUserData] = useState({
    id: '',
    email: '',
    businessName: '',
    businessLocation: '',
    phone: '',
    role: '',
    businessLogo: '',
    businessLatitude: null as number | null,
    businessLongitude: null as number | null
  });
  const [logoUploading, setLogoUploading] = useState(false);
  const [locationTracking, setLocationTracking] = useState(false);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [sellersData, setSellersData] = useState<any[]>([]);
  const [isSystemAdmin, setIsSystemAdmin] = useState(false); // ✅ KUBADILISHWA: Ongeza state mpya
  
  // States for edit profile modal
  const [editModalVisible, setEditModalVisible] = useState(false);
  const [editFormData, setEditFormData] = useState({
    name: '',
    phone: '',
    businessName: '',
    businessLocation: '',
    businessType: '',
    businessDescription: ''
  });
  const [updatingProfile, setUpdatingProfile] = useState(false);
  const [editFromScore, setEditFromScore] = useState(false);

  // Registration success score (same checklist mechanics as the super-admin
  // certification page, limited to the fields an owner can fill here).
  const [registrationScore, setRegistrationScore] = useState<RegistrationScore | null>(null);
  const [scoreLoading, setScoreLoading] = useState(false);

  // Branch context (non-branch businesses keep the defaults and never see the
  // branch card). A branch admin with 'unselected' is redirected to the picker
  // before operational data is shown.
  const [branchInfo, setBranchInfo] = useState<{
    structure: string;
    context: string;
    current: any | null;
    options: any[];
  }>({ structure: 'non_branch', context: 'non_branch', current: null, options: [] });

  // Badilisha nenosiri modal
  const [passwordModalVisible, setPasswordModalVisible] = useState(false);
  const [passwordForm, setPasswordForm] = useState({
    current: '',
    newPass: '',
    confirm: ''
  });
  const [changingPassword, setChangingPassword] = useState(false);
  const [updatingSellerStatus, setUpdatingSellerStatus] = useState<string | null>(null);
  const [deletingSellerId, setDeletingSellerId] = useState<string | null>(null);

  // Seller branch assignment (branch businesses only). The selected branch is
  // saved through PUT /api/admin/users/{id}/branch, which re-verifies that the
  // branch belongs to this business.
  const [assigningBranchSellerId, setAssigningBranchSellerId] = useState<string | null>(null);
  const [branchPickerSeller, setBranchPickerSeller] = useState<any | null>(null);

  useEffect(() => {
    loadUserData();
  }, [lang]);

  useEffect(() => {
    if (!userData.businessName) return;
    const stop = registerLive<any[]>(
      SELLERS_CACHE_KEY,
      async () => {
        const token = await AsyncStorage.getItem('userToken');
        if (!token) throw new Error('sync failed');
        // Business scoping comes from the verified JWT (business_id) on the
        // server. The name used to be sent as ?business=..., but that matched
        // users.business_name byte-for-byte, so sellers whose spelling differed
        // from their admin's were silently dropped. Do not re-add a name filter
        // here: AdminController::users() already returns only this admin's
        // business.
        const res = await fetchWithTimeout(
          `${API_BASE_URL}/api/admin/users?role=seller`,
          {
          method: 'GET',
          headers: {
            'Authorization': `Bearer ${token}`,
            'Content-Type': 'application/json',
            'ngrok-skip-browser-warning': 'true',
            'Accept': 'application/json'
          },
        });
        if (!res.ok) throw new Error('sync failed');
        const data = await res.json();
        return pickSellers(data.users || data);
      },
      (data) => { setSellersData(pickSellers(data)); setLoading(false); }
    );
    return stop;
  }, [lang, userData.businessName]);

  const loadBranchData = async () => {
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) return;

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/branches`, {
        method: 'GET',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
      });

      if (!response.ok) return;
      const data = await response.json();

      const structure = data.business?.business_structure || 'non_branch';
      const context = data.context?.branch_context || 'non_branch';
      const options = Array.isArray(data.branches) ? data.branches : [];
      const storedId = data.context?.branch_id || (await AsyncStorage.getItem('branchId')) || '';
      const current = options.find((branch: any) => branch.id === storedId) || null;

      setBranchInfo({ structure, context, current, options });
      await AsyncStorage.multiSet([
        ['branchContext', context],
        ['businessStructure', structure],
        ['branchId', storedId],
      ]);

      const role = (await AsyncStorage.getItem('userRole')) || '';
      if (
        structure === 'branch' &&
        context === 'unselected' &&
        ['admin', 'super_admin', 'system_admin'].includes(role)
      ) {
        router.replace('/select-branch' as any);
      }
    } catch (error) {
      // The server still enforces the branch on every request; the card just
      // keeps the last known labels until the next refresh.
    }
  };

  const loadUserData = async () => {
    try {
      const userDataStr = await AsyncStorage.getItem('userData');
      const userToken = await AsyncStorage.getItem('userToken');
      
      if (!userToken) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        await signOut();
        router.replace('/(tabs)');
        return;
      }

      if (userDataStr) {
        const user = JSON.parse(userDataStr);
        const businessName = user.businessName || user.business_name || t('admin_dashboard.business');
        const businessLocation = user.businessLocation || user.business_location || t('admin_dashboard.business_location');
        
        setUserData({
          id: user.id || '',
          email: user.email || '',
          businessName: businessName,
          businessLocation: businessLocation,
          phone: user.phone || t('admin_dashboard.no_phone'),
          role: user.role || '',
          businessLogo: user.business_logo_url || '',
          businessLatitude: typeof user.business_latitude === 'number' ? user.business_latitude : null,
          businessLongitude: typeof user.business_longitude === 'number' ? user.business_longitude : null
        });

        // Super admin is a database role (promoted by the technician),
        // never a hardcoded email. 'system_admin' is the legacy spelling.
        const isAdmin = ['super_admin', 'system_admin'].includes(user.role || '');
        setIsSystemAdmin(isAdmin);
        console.log('👑 System Admin Check:', { role: user.role, isSystemAdmin: isAdmin });

        // Set initial form data
        setEditFormData({
          name: user.full_name || t('admin_dashboard.profile_full_name'),
          phone: user.phone || '',
          businessName: businessName,
          businessLocation: businessLocation,
          businessType: user.business_type || '',
          businessDescription: user.business_description || ''
        });

        // Branch context drives the Branch Data card and may redirect a
        // branch admin to the selection screen.
        loadBranchData();

        // ✅ KUBADILISHWA: Pita business name kwa loadSellersData
        await loadSellersData();

        // Pull the authoritative profile so the edit form always shows the
        // stored business type/description. Runs in the background (it only
        // feeds the edit modal) so it never delays the first paint.
        loadProfileIntoEditForm();
        loadRegistrationScore();
      }
    } catch (error) {
      console.error('Error loading user data:', error);
      const errorMessage = error instanceof Error ? error.message : t('admin_dashboard.error_update');
      Alert.alert(t('app.error'), errorMessage);
    } finally {
      setLoading(false);
    }
  };

  // ✅ KUBADILISHWA: Function ya kusimamia mfumo (system admin)
  const handleSystemAdmin = () => {
    console.log('🚀 Navigating to System Admin');
    router.push('/system_admin');
  };

  // Business scoping is derived server-side from the JWT's business_id, so no
  // business name is passed in and none is compared here. Comparing
  // user.business_name against the admin's own string was what hid sellers
  // whose spelling differed (e.g. "Shirima Spare Part" vs "Shirima spare part").
  const loadSellersData = async () => {
    try {
        const token = await AsyncStorage.getItem('userToken');
        if (!token) return;

        const cachedSellers = await getCache<any[]>(SELLERS_CACHE_KEY);
        if (cachedSellers) { setSellersData(pickSellers(cachedSellers)); }

        const response = await fetchWithTimeout(
            `${API_BASE_URL}/api/admin/users?role=seller`,
            {
            method: 'GET',
            headers: {
                'Authorization': `Bearer ${token}`,
                'Content-Type': 'application/json',
                'ngrok-skip-browser-warning': 'true',
                'Accept': 'application/json'
            },
        });

        console.log('📊 Sellers response status:', response.status);

        if (response.ok) {
            const data = await response.json();
            const sellers = pickSellers(data.users || data);

            console.log('🛍️ Wauzaji waliofilter:', sellers.length);
            setSellersData(sellers);
            setCache(SELLERS_CACHE_KEY, sellers).catch(() => {});
        } else {
            const errorText = await response.text();
            console.error('❌ Error loading sellers:', errorText);
            Alert.alert(t('app.error'), t('admin_dashboard.error_sellers'));
        }
    } catch (error) {
        console.error('❌ Error loading sellers data:', error);
        const cachedSellers = await getCache<any[]>(SELLERS_CACHE_KEY);
        if (cachedSellers) { setSellersData(pickSellers(cachedSellers)); return; }
        Alert.alert(t('app.error'), t('admin_dashboard.error_network'));
    }
  };

  // Pull the authoritative profile (includes business_type and
  // business_description saved from the AI-import page or this modal) so
  // the edit form always prefills the stored values, and keep the local
  // cache in sync for other pages.
  const loadProfileIntoEditForm = async () => {
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) return;

      const res = await fetchWithTimeout(`${API_BASE_URL}/api/user/profile`, {
        method: 'GET',
        headers: {
          'Authorization': `Bearer ${token}`,
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
      });
      if (!res.ok) return;
      const profile = await res.json();
      if (!profile) return;

      setEditFormData((prev) => ({
        ...prev,
        businessType: profile.business_type || '',
        businessDescription: profile.business_description || ''
      }));

      const cached = await AsyncStorage.getItem('userData');
      if (cached) {
        const user = JSON.parse(cached);
        await AsyncStorage.setItem('userData', JSON.stringify({
          ...user,
          business_type: profile.business_type || '',
          business_description: profile.business_description || ''
        }));
      }
    } catch (error) {
      // Offline: the modal falls back to the cached values.
      console.error('Error loading profile into edit form:', error);
    }
  };

  // Registration completeness for this admin's own business. The server
  // computes it from real rows, so the bar cannot drift from the profile.
  const loadRegistrationScore = async () => {
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) return;

      setScoreLoading(true);
      const res = await fetchWithTimeout(
        `${API_BASE_URL}/api/admin/registration-score?locale=${encodeURIComponent(lang)}`,
        {
          method: 'GET',
          headers: {
            'Authorization': `Bearer ${token}`,
            'ngrok-skip-browser-warning': 'true',
            'Accept': 'application/json'
          },
        }
      );
      if (!res.ok) return;

      const data = await res.json();
      if (!data?.success) return;

      setRegistrationScore({
        completeness: Number(data.completeness) || 0,
        missing: Array.isArray(data.missing) ? data.missing : [],
        missing_labels: Array.isArray(data.missing_labels) ? data.missing_labels : [],
        requirements: Array.isArray(data.requirements) ? data.requirements : [],
      });
    } catch (error) {
      console.error('Error loading registration score:', error);
    } finally {
      setScoreLoading(false);
    }
  };

  const handleRefresh = async () => {
    setRefreshing(true);
    try {
      await Promise.all([loadSellersData(), loadRegistrationScore()]);
    } catch (error) {
      console.error('Error refreshing data:', error);
      const errorMessage = error instanceof Error ? error.message : t('admin_dashboard.error_update');
      Alert.alert(t('app.error'), errorMessage);
    } finally {
      setRefreshing(false);
    }
  };

  // Edit Profile Functions
  const handleOpenRegistration = () => {
    setEditFromScore(true);
    setEditModalVisible(true);
  };

  const handleUpdateProfile = async () => {
    if (!editFormData.businessName.trim() || !editFormData.businessLocation.trim()) {
      Alert.alert(t('app.error'), t('admin_dashboard.business_placeholder'));
      return;
    }

    setUpdatingProfile(true);
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) return;

      if (!(await requireNetwork())) return;

      console.log('📡 Updating profile to:', `${API_BASE_URL}/api/user/profile`);
      console.log('📝 Data being sent:', editFormData);

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/user/profile`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({
          full_name: editFormData.name,
          phone: editFormData.phone,
          business_name: editFormData.businessName,
          business_location: editFormData.businessLocation,
          business_type: (editFormData.businessType || '').trim(),
          business_description: (editFormData.businessDescription || '').trim()
        }),
      });

      if (response.ok) {
        const updatedData = await response.json();
        console.log('✅ Profile update successful:', updatedData);
        
        // Update user data in state
        setUserData(prev => ({
          ...prev,
          businessName: editFormData.businessName,
          businessLocation: editFormData.businessLocation,
          phone: editFormData.phone
        }));

        // Update AsyncStorage
        const currentUserData = await AsyncStorage.getItem('userData');
        if (currentUserData) {
          const user = JSON.parse(currentUserData);
          const updatedUserData = {
            ...user,
            businessName: editFormData.businessName,
            businessLocation: editFormData.businessLocation,
            phone: editFormData.phone,
            full_name: editFormData.name,
            business_type: (editFormData.businessType || '').trim(),
            business_description: (editFormData.businessDescription || '').trim()
          };
          await AsyncStorage.setItem('userData', JSON.stringify(updatedUserData));
        }

        setEditModalVisible(false);
        Alert.alert(t('app.success'), t('admin_dashboard.success_update'));
        
        // ✅ KUBADILISHWA: Reload wauzaji baada ya kubadilisha jina la biashara
        await Promise.all([loadSellersData(), loadRegistrationScore()]);
      } else {
        const errorText = await response.text();
        console.error('❌ Profile update failed:', response.status, errorText);
        throw new Error(t('admin_dashboard.error_update'));
      }
    } catch (error) {
      console.error('❌ Error updating profile:', error);
      Alert.alert(t('app.error'), t('admin_dashboard.error_update'));
    } finally {
      setUpdatingProfile(false);
    }
  };

  const handleChangePassword = async () => {
    const { current, newPass, confirm } = passwordForm;

    if (!current || !newPass || !confirm) {
      Alert.alert(t('app.error'), t('admin_dashboard.password_fields_required'));
      return;
    }

    if (newPass !== confirm) {
      Alert.alert(t('app.error'), t('admin_dashboard.password_mismatch'));
      return;
    }

    if (newPass.length < 6) {
      Alert.alert(t('app.error'), t('admin_dashboard.password_too_short'));
      return;
    }

    setChangingPassword(true);
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        return;
      }

      if (!(await requireNetwork())) return;

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/user/password`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({
          current_password: current,
          new_password: newPass,
          confirm_password: confirm
        }),
      });

      const responseText = await response.text();
      let data: any = {};
      try { data = JSON.parse(responseText); } catch { /* non-JSON error body */ }

      if (response.ok) {
        setPasswordModalVisible(false);
        setPasswordForm({ current: '', newPass: '', confirm: '' });
        Alert.alert(t('admin_dashboard.password_success_title'), t('admin_dashboard.password_success'));
      } else {
        Alert.alert(t('app.error'), data.error || t('admin_dashboard.password_change_failed'));
      }
    } catch (error: any) {
      console.error('❌ Error changing password:', error);
      Alert.alert(t('app.error'), error?.message || t('admin_dashboard.password_change_failed'));
    } finally {
      setChangingPassword(false);
    }
  };

  const closePasswordModal = () => {
    setPasswordModalVisible(false);
    setPasswordForm({ current: '', newPass: '', confirm: '' });
  };

  // Seller Management Functions
  // Assigns a seller to one of this admin's branches (or clears it). The
  // server re-verifies that the branch belongs to the same business, so a
  // tampered id cannot cross tenants. Mirrors the website seller list.
  const handleAssignSellerBranch = async (seller: any, branchId: string | null) => {
    if (!seller || !(await requireNetwork())) return;

    setAssigningBranchSellerId(seller.id);

    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        return;
      }

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/users/${seller.id}/branch`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'ngrok-skip-browser-warning': 'true',
        },
        body: JSON.stringify({ branch_id: branchId }),
      });
      const data = await response.json();

      if (!response.ok) {
        throw new Error(data.error || 'Imeshindikana kuweka tawi');
      }

      const branch = branchInfo.options.find((item: any) => item.id === branchId) || null;
      setSellersData((prev) => {
        const next = prev.map((item) => item.id === seller.id
          ? {
              ...item,
              branch_id: branch ? branch.id : null,
              branch_name: branch ? branch.branch_name : null,
              branch_location: branch ? branch.location : null,
            }
          : item);
        setCache(SELLERS_CACHE_KEY, next).catch(() => {});
        return next;
      });
      setBranchPickerSeller(null);
      Alert.alert(t('app.success'), data.message || 'Muuzaji amewekwa kwenye tawi');
    } catch (error: any) {
      Alert.alert(t('app.error'), error?.message || 'Imeshindikana kuweka tawi');
    } finally {
      setAssigningBranchSellerId(null);
    }
  };

  const handleApproveSeller = async (sellerId: string) => {
    try {
      setUpdatingSellerStatus(sellerId);
      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        return;
      }

      if (!(await requireNetwork())) return;

      console.log('✅ Inathibitisha muuzaji:', sellerId);
      
      const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/users/${sellerId}/status`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({ status: 'approved' }),
      });

      console.log('📊 Response status:', response.status);
      
      if (response.ok) {
        const result = await response.json();
        console.log('✅ Seller approval successful:', result);
        Alert.alert(t('app.success'), t('admin_dashboard.success_approve'));
        await loadSellersData();
      } else {
        const errorText = await response.text();
        console.error('❌ Server error:', errorText);
        throw new Error(t('admin_dashboard.error_approve'));
      }
    } catch (error) {
      console.error('❌ Error approving seller:', error);
      Alert.alert(t('app.error'), t('admin_dashboard.error_approve'));
    } finally {
      setUpdatingSellerStatus(null);
    }
  };

  const handleRejectSeller = async (sellerId: string) => {
    try {
      setUpdatingSellerStatus(sellerId);
      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        return;
      }

      if (!(await requireNetwork())) return;

      console.log('❌ Inabatilisha muuzaji:', sellerId);
      
      const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/users/${sellerId}/status`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({ status: 'rejected' }),
      });

      console.log('📊 Response status:', response.status);
      
      if (response.ok) {
        const result = await response.json();
        console.log('✅ Seller rejection successful:', result);
        Alert.alert(t('app.success'), t('admin_dashboard.success_reject'));
        await loadSellersData();
      } else {
        const errorText = await response.text();
        console.error('❌ Server error:', errorText);
        throw new Error(t('admin_dashboard.error_network'));
      }
    } catch (error) {
      console.error('❌ Error rejecting seller:', error);
      Alert.alert(t('app.error'), t('admin_dashboard.error_network'));
    } finally {
      setUpdatingSellerStatus(null);
    }
  };

  // ✅ KUBADILISHWA: Function ya kufuta muuzaji kabisa kutumia DELETE endpoint
  const handleDeleteSellerPermanently = async (sellerId: string, sellerName: string) => {
    Alert.alert(
      t('admin_dashboard.delete_permanent'),
      `${t('admin_dashboard.confirm_delete', { name: sellerName })}\n\n⚠️ ${t('admin_dashboard.error_network')}`,
      [
        { text: t('admin_dashboard.cancel'), style: 'cancel' },
        {
          text: t('admin_dashboard.delete_permanent'),
          style: 'destructive',
          onPress: async () => {
            try {
              setDeletingSellerId(sellerId);
              const token = await AsyncStorage.getItem('userToken');
              if (!token) {
                Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
                return;
              }

              if (!(await requireNetwork())) return;

              console.log('🗑️ Inafuta muuzaji kabisa:', sellerId);
              
              // Tumia DELETE endpoint mpya
              const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/users/${sellerId}`, {
                method: 'DELETE',
                headers: {
                  'Authorization': `Bearer ${token}`,
                  'Content-Type': 'application/json',
                  'ngrok-skip-browser-warning': 'true',
                  'Accept': 'application/json'
                },
              });

              console.log('📊 Delete response status:', response.status);
              
              if (response.ok) {
                const result = await response.json();
                console.log('✅ Seller permanently deleted:', result);
                
                let warningExtra = '';
                if (result.warnings?.hadSales || result.warnings?.hadProducts) {
                  warningExtra = '\n\n' + t('admin_dashboard.delete_warning_products');
                }
                
                Alert.alert(
                  t('app.success'),
                  `${t('admin_dashboard.delete_success', { name: sellerName })}${warningExtra}`,
                  [{ 
                    text: t('app.ok'), 
                    onPress: () => loadSellersData()
                  }]
                );
              } else {
                const errorText = await response.text();
                console.error('❌ Delete server error:', errorText);
                
                // Jaribu fallback kama DELETE endpoint haipo
                if (response.status === 404 || response.status === 405) {
                  console.log('⚠️ DELETE endpoint not available, using fallback');
                  await handleDeleteSellerFallback(sellerId, sellerName);
                } else {
                  throw new Error(`HTTP ${response.status}: ${errorText}`);
                }
              }
            } catch (error) {
              console.error('❌ Error deleting seller permanently:', error);
              Alert.alert(t('app.error'), t('admin_dashboard.error_network'));
            } finally {
              setDeletingSellerId(null);
            }
          }
        }
      ]
    );
  };

  // Fallback function kama DELETE endpoint haipo
  const handleDeleteSellerFallback = async (sellerId: string, sellerName: string) => {
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) return;

      if (!(await requireNetwork())) return;

      console.log('🔄 Using fallback delete method for seller:', sellerId);
      
      // Fallback: Weka status kuwa 'inactive' kwa sasa
      const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/users/${sellerId}/status`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({ status: 'inactive' }),
      });

      if (response.ok) {
        const result = await response.json();                console.log('✅ Fallback delete successful:', result);
        
        Alert.alert(
          t('app.success'),
          `${t('admin_dashboard.delete_fallback_success', { name: sellerName })}\n\n${t('admin_dashboard.delete_fallback_contact')}`,
          [{ 
            text: t('app.ok'), 
            onPress: () => loadSellersData()
          }]
        );
      } else {
        const errorText = await response.text();
        throw new Error(`Fallback failed: HTTP ${response.status}: ${errorText}`);
      }
    } catch (error) {
      console.error('Fallback error:', error);
      Alert.alert(t('app.error'), `${t('admin_dashboard.error_network')}\n${t('admin_dashboard.delete_fallback_contact')}`);
      throw error;
    }
  };

  // Function ya kumfuta muuzaji (kwa pending sellers)
  const handleDeleteSeller = async (sellerId: string, sellerName: string) => {
    Alert.alert(
      t('admin_dashboard.delete_confirm'),
      t('admin_dashboard.delete_confirm_text', { name: sellerName }),
      [
        { text: t('admin_dashboard.cancel'), style: 'cancel' },
        {
          text: t('admin_dashboard.delete'),
          style: 'destructive',
          onPress: async () => {
            try {
              const token = await AsyncStorage.getItem('userToken');
              if (!token) {
                Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
                return;
              }

              if (!(await requireNetwork())) return;

              console.log('🗑️ Inafuta muuzaji (inactive):', sellerId);
              
              // Weka status ya 'inactive'
              const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/users/${sellerId}/status`, {
                method: 'PUT',
                headers: {
                  'Authorization': `Bearer ${token}`,
                  'Content-Type': 'application/json',
                  'ngrok-skip-browser-warning': 'true',
                  'Accept': 'application/json'
                },
                body: JSON.stringify({ status: 'inactive' }),
              });

              console.log('📊 Delete response status:', response.status);
              
              if (response.ok) {
                const result = await response.json();
                console.log('✅ Seller deactivated:', result);
                Alert.alert(t('app.success'), t('admin_dashboard.success_reject'));
                await loadSellersData();
              } else {
                const errorText = await response.text();
                console.error('❌ Server error:', errorText);
                throw new Error(`HTTP ${response.status}: ${errorText}`);
              }
            } catch (error) {
              console.error('❌ Error deactivating seller:', error);
              Alert.alert(t('app.error'), t('admin_dashboard.error_network'));
            }
          }
        }
      ]
    );
  };

  // 🧭 TRACK / UPDATE LOCATION — captures the admin's current GPS pin so customers
  // can reach the shop with Twende Dukani. The button NEVER disappears: after the
  // first capture it becomes "Badili Eneo" so the location can be updated anytime.
  const handleTrackLocation = async () => {
    try {
      const { status } = await Location.requestForegroundPermissionsAsync();
      if (status !== 'granted') {
        Alert.alert(t('app.error'), t('admin_dashboard.track_location_permission'));
        return;
      }

      setLocationTracking(true);
      const position = await Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.High });
      const lat = position.coords.latitude;
      const lng = position.coords.longitude;

      // 🔍 Decode the real area name so we store the place, not just coordinates.
      const areaName = await reverseGeocode(lat, lng);
      setLocationTracking(false);

      // 🔒 Confirm before saving — prevents accidental captures.
      Alert.alert(
        t('admin_dashboard.location_confirm_title'),
        t('admin_dashboard.location_confirm_message', {
          area: areaName || `${lat.toFixed(5)}, ${lng.toFixed(5)}`,
        }),
        [
          { text: t('admin_dashboard.cancel'), style: 'cancel' },
          {
            text: t('admin_dashboard.location_confirm_yes'),
            onPress: () => saveBusinessLocation(lat, lng, areaName),
          },
        ]
      );
    } catch (error: any) {
      console.error('❌ Track location error:', error);
      setLocationTracking(false);
      Alert.alert(t('app.error'), error?.message || t('admin_dashboard.track_location_error'));
    }
  };

  // 💾 Saves the confirmed coordinates + decoded area name to the server.
  const saveBusinessLocation = async (lat: number, lng: number, areaName: string) => {
    setLocationTracking(true);
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        return;
      }

      if (!(await requireNetwork())) { setLocationTracking(false); return; }

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/user/profile`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({
          business_latitude: lat,
          business_longitude: lng,
          ...(areaName ? { business_location: areaName } : {}),
        }),
      });

      if (!response.ok) {
        const errorText = await response.text();
        console.error('❌ Profile update failed:', response.status, errorText);
        let message = t('admin_dashboard.track_location_error');
        try {
          const data = JSON.parse(errorText);
          if (typeof data?.error === 'string' && data.error.trim()) {
            message = data.error;
          }
        } catch { /* non-JSON error body */ }
        throw new Error(message);
      }

      const updated = await response.json();
      const savedLatitude = updated.user?.business_latitude;
      const savedLongitude = updated.user?.business_longitude;
      if (savedLatitude == null || savedLongitude == null) {
        throw new Error(t('admin_dashboard.track_location_error'));
      }
      const latitude = Number(savedLatitude);
      const longitude = Number(savedLongitude);
      const savedLocation = updated.user?.business_location || areaName;

      setUserData((prev) => ({
        ...prev,
        businessLatitude: latitude,
        businessLongitude: longitude,
        businessLocation: savedLocation || prev.businessLocation,
      }));

      const cached = await AsyncStorage.getItem('userData');
      if (cached) {
        const user = JSON.parse(cached);
        await AsyncStorage.setItem('userData', JSON.stringify({
          ...user,
          business_latitude: latitude,
          business_longitude: longitude,
          business_location: savedLocation || user.business_location,
          businessLocation: savedLocation || user.businessLocation,
        }));
      }

      Alert.alert(t('admin_dashboard.track_location_success_title'), t('admin_dashboard.track_location_success'));
      loadRegistrationScore();
    } catch (error: any) {
      console.error('❌ Save location error:', error);
      Alert.alert(t('app.error'), error?.message || t('admin_dashboard.track_location_error'));
    } finally {
      setLocationTracking(false);
    }
  };

  // 🖼️ Upload the business logo (picks → Cloudinary → saves URL to the server)
  const handleChangeLogo = async () => {
    try {
      const perm = await ImagePicker.requestMediaLibraryPermissionsAsync();
      if (!perm.granted) {
        Alert.alert(t('app.error'), t('admin_dashboard.logo_permission_denied'));
        return;
      }

      const result = await ImagePicker.launchImageLibraryAsync({
        mediaTypes: ImagePicker.MediaTypeOptions.Images,
        quality: 0.8,
        allowsEditing: true,
        aspect: [1, 1],
      });

      if (result.canceled || !result.assets?.[0]) return;

      setLogoUploading(true);
      if (!(await requireNetwork())) { setLogoUploading(false); return; }
      const cloudinaryResult = await uploadToCloudinary(result.assets[0].uri, 'image');

      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        Alert.alert(t('app.error'), t('admin_dashboard.error_auth'));
        return;
      }

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/user/profile`, {
        method: 'PUT',
        headers: {
          'Authorization': `Bearer ${token}`,
          'Content-Type': 'application/json',
          'ngrok-skip-browser-warning': 'true',
          'Accept': 'application/json'
        },
        body: JSON.stringify({ business_logo_url: cloudinaryResult.secure_url }),
      });

      if (!response.ok) {
        throw new Error(t('admin_dashboard.logo_error'));
      }

      const updated = await response.json();
      const newLogo = updated.user?.business_logo_url;

      setUserData((prev) => ({ ...prev, businessLogo: newLogo }));

      const cached = await AsyncStorage.getItem('userData');
      if (cached) {
        const user = JSON.parse(cached);
        await AsyncStorage.setItem('userData', JSON.stringify({ ...user, business_logo_url: newLogo }));
      }

      Alert.alert(t('admin_dashboard.logo_success_title'), t('admin_dashboard.logo_success'));
      loadRegistrationScore();
    } catch (error: any) {
      console.error('❌ Logo upload error:', error);
      Alert.alert(t('app.error'), error?.message || t('admin_dashboard.logo_error'));
    } finally {
      setLogoUploading(false);
    }
  };

  const hasLocation =
    typeof userData.businessLatitude === 'number' &&
    typeof userData.businessLongitude === 'number';

  const handleLogout = async () => {
    Alert.alert(
      t('admin_dashboard.confirm_logout'),
      t('admin_dashboard.confirm_logout_text'),
      [
        { text: t('admin_dashboard.cancel'), style: 'cancel' },
        {
          text: t('admin_dashboard.confirm_logout'),
          style: 'destructive',
          onPress: async () => {
            try {
              await signOut();
              router.replace('/(tabs)');
            } catch (error) {
              console.error('Error during logout:', error);
              Alert.alert(t('app.error'), t('admin_dashboard.confirm_logout_error'));
            }
          }
        }
      ]
    );
  };

  if (loading) {
    return (
      <SafeAreaView style={styles.screenSafe} edges={['top']}>
        <View style={styles.center}>
          <SmartCartLoader size="large" color="#3498db" />
          <Text style={styles.loadingText}>{t('admin_dashboard.loading')}</Text>
        </View>
      </SafeAreaView>
    );
  }

  const score = registrationScore?.completeness ?? 0;
  const missingLabels = registrationScore?.missing_labels ?? [];
  const missingIdSet = new Set(missingLabels.map((item) => item.id));
  const scoreColor = score >= 100 ? '#2ecc71' : score >= 60 ? '#f39c12' : '#e74c3c';

  return (
    <SafeAreaView style={styles.screenSafe} edges={['top']}>
    <ScrollView 
      style={styles.container} 
      contentContainerStyle={styles.scrollContent}
      showsVerticalScrollIndicator={false}
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={handleRefresh}
          colors={['#3498db']}
          tintColor="#3498db"
        />
      }
    >
      {/* Header */}
      <View style={styles.header}>
        <View style={styles.headerLeft}>
          <View style={styles.titleContainer}>
            <Text style={styles.title} numberOfLines={1}>{t('admin_dashboard.title')}</Text>
            <Text style={styles.subtitle} numberOfLines={1}>{userData.email}</Text>
          </View>
          
          {/* ✅ KUBADILISHWA: Ongeza button ya System Admin kama user ni admin */}
          {isSystemAdmin && (
            <TouchableOpacity 
              onPress={handleSystemAdmin} 
              style={styles.systemAdminButton}
            >
              <Ionicons name="settings" size={16} color="#9b59b6" />
              <Text style={styles.systemAdminText}>{t('admin_dashboard.manage_system')}</Text>
            </TouchableOpacity>
          )}
        </View>
        
        <View style={styles.headerRight}>
          <View style={styles.iconButtonsRow}>
            <TouchableOpacity onPress={handleRefresh} style={styles.iconButton}>
              <Ionicons name="refresh" size={22} color="#3498db" />
            </TouchableOpacity>
            <TouchableOpacity
              onPress={() => router.push('/msimamizi/mipangilio' as any)}
              style={styles.iconButton}
              accessibilityLabel="Mipangilio"
            >
              <Ionicons name="settings-outline" size={22} color="#3498db" />
            </TouchableOpacity>
          </View>
          
          <TouchableOpacity style={styles.userInfo} onPress={handleLogout}>
            <Ionicons name="person-circle" size={34} color="#3498db" />
            <Text style={styles.logoutText}>{t('admin_dashboard.logout')}</Text>
          </TouchableOpacity>
        </View>
      </View>

      {/* Business Card */}
      <View style={styles.businessCard}>
        <View style={styles.businessCardHeader}>
          {userData.businessLogo ? (
            <ZoomableImage
              uri={userData.businessLogo}
              style={styles.businessLogo}
              name={userData.businessName}
            />
          ) : (
            <View style={[styles.businessLogo, styles.businessLogoPlaceholder]}>
              <Ionicons name="storefront-outline" size={30} color="#3498db" />
            </View>
          )}
          <View style={styles.businessCardInfo}>
            <Text style={styles.businessName}>{userData.businessName}</Text>
            <Text style={styles.businessLocation}>{userData.businessLocation}</Text>
            <Text style={styles.businessInfo}>{userData.phone}</Text>
          </View>
          <TouchableOpacity style={styles.logoUploadButton} onPress={handleChangeLogo} disabled={logoUploading}>
            {logoUploading ? (
              <SmartCartLoader size="compact" color="#3498db" />
            ) : (
              <Ionicons name="camera" size={18} color="#3498db" />
            )}
          </TouchableOpacity>
        </View>
        <View style={styles.statusIndicator}>
          <Ionicons name="shield-checkmark" size={14} color="#2ecc71" />
          <Text style={styles.statusText}>
            {isSystemAdmin ? t('admin_dashboard.system_admin') : t('admin_dashboard.admin')}
          </Text>
        </View>
        <View style={styles.filterInfo}>
          <Ionicons name="funnel-outline" size={12} color="#3498db" />
          <Text style={styles.filterText}>
            {t('admin_dashboard.filter_text', { name: userData.businessName })}
          </Text>
        </View>

        {/* 🧭 Track / Update Location — always visible. Becomes "Badili Eneo" once set. */}
        <TouchableOpacity
          style={styles.trackLocationButton}
          onPress={handleTrackLocation}
          disabled={locationTracking}
          activeOpacity={0.85}
        >
          {locationTracking ? (
            <>
              <SmartCartLoader size="compact" color="#ffffff" />
              <Text style={styles.trackLocationButtonText}>{t('admin_dashboard.track_location_loading')}</Text>
            </>
          ) : (
            <>
              <Ionicons name={hasLocation ? 'refresh' : 'navigate'} size={16} color="white" />
              <Text style={styles.trackLocationButtonText}>
                {hasLocation ? t('admin_dashboard.change_location') : t('admin_dashboard.track_location')}
              </Text>
            </>
          )}
        </TouchableOpacity>
      </View>

      {/* Branch Data — only for branch businesses. Order: Business Data →
          Branch Data → Scheduled Alarms → Sellers. */}
      {branchInfo.structure === 'branch' && (
        <View style={styles.branchCard}>
          <View style={styles.branchCardHeader}>
            <View style={{ flexDirection: 'row', alignItems: 'center', gap: 6 }}>
              <Ionicons name="business" size={16} color="#2c3e50" />
              <Text style={styles.branchCardTitle}>Taarifa za Tawi</Text>
            </View>
            <View style={styles.branchBadge}>
              <Text style={styles.branchBadgeText}>
                {branchInfo.context === 'cross_branch' ? 'Matawi Yote' : 'Tawi la Sasa'}
              </Text>
            </View>
          </View>

          {branchInfo.context === 'cross_branch' ? (
            <>
              <Text style={styles.branchLocationText}>
                Muhtasari wa biashara nzima — matawi {branchInfo.options.length}
              </Text>
              {branchInfo.options.map((branch: any) => (
                <View key={branch.id} style={styles.branchListRow}>
                  <Ionicons name="business-outline" size={14} color="#3498db" />
                  <View style={{ flex: 1 }}>
                    <Text style={styles.branchListName}>{branch.branch_name}</Text>
                    <Text style={styles.branchListLocation}>
                      {branch.location || 'Eneo halijachukuliwa'}
                    </Text>
                  </View>
                </View>
              ))}
            </>
          ) : branchInfo.context === 'unselected' ? (
            <Text style={styles.branchLocationText}>
              Hakuna tawi lililowekwa kwako. Wasiliana na msimamizi wa biashara.
            </Text>
          ) : (
            <>
              <Text style={styles.branchNameText}>{branchInfo.current?.branch_name || '—'}</Text>
              <Text style={styles.branchLocationText}>
                {branchInfo.current?.location || 'Eneo halijachukuliwa'}
              </Text>
            </>
          )}

          {['admin', 'super_admin', 'system_admin'].includes(userData.role) && (
            <TouchableOpacity
              style={styles.branchSwitchBtn}
              onPress={() => router.push('/select-branch' as any)}
              activeOpacity={0.85}
            >
              <Ionicons name="swap-horizontal" size={15} color="#ffffff" />
              <Text style={styles.branchSwitchText}>
                {branchInfo.context === 'cross_branch' ? 'Chagua Tawi' : 'Badili Tawi'}
              </Text>
            </TouchableOpacity>
          )}
        </View>
      )}

      {/* Registration success score */}
      <TouchableOpacity
        style={styles.scoreCard}
        onPress={handleOpenRegistration}
        activeOpacity={0.85}
      >
        <View style={styles.scoreHeader}>
          <View style={styles.scoreTitleRow}>
            <Ionicons name="ribbon-outline" size={18} color={scoreColor} />
            <Text style={styles.scoreTitle}>{t('admin_dashboard.registration_score')}</Text>
          </View>
          {scoreLoading ? (
            <SmartCartLoader size="compact" color={scoreColor} />
          ) : (
            <Text style={[styles.scoreValue, { color: scoreColor }]}>{score}%</Text>
          )}
        </View>

        <View style={styles.scoreBar}>
          <View
            style={[
              styles.scoreBarFill,
              { width: `${Math.max(0, Math.min(100, score))}%`, backgroundColor: scoreColor },
            ]}
          />
        </View>

        <Text style={styles.scoreHint}>
          {!registrationScore
            ? t('admin_dashboard.registration_unavailable')
            : missingLabels.length
              ? t('admin_dashboard.registration_missing', { count: missingLabels.length })
              : t('admin_dashboard.registration_complete')}
        </Text>

        {missingLabels.length > 0 && (
          <View style={styles.scoreChips}>
            {missingLabels.map((item) => (
              <View key={item.id} style={styles.scoreChip}>
                <Text style={styles.scoreChipText}>{item.label}</Text>
              </View>
            ))}
          </View>
        )}

        <View style={styles.scoreActionRow}>
          <Text style={[styles.scoreAction, { color: scoreColor }]}>
            {missingLabels.length
              ? t('admin_dashboard.registration_finish')
              : t('admin_dashboard.registration_view')}
          </Text>
          <Ionicons name="chevron-forward" size={16} color={scoreColor} />
        </View>
      </TouchableOpacity>

      {/* Sellers List Section */}
      <View style={styles.section}>
        <View style={styles.sectionHeader}>
          <Text style={styles.sectionTitle}>
            {t('admin_dashboard.sellers')}
          </Text>
          <View style={styles.sectionHeaderActions}>
            {/* Always rendered: inviting a seller must not depend on whether
                the business has branches. */}
            <TouchableOpacity
              style={styles.inviteButton}
              onPress={() => router.push('/msimamizi/alika-muuzaji' as any)}
              accessibilityRole="button"
              accessibilityLabel={t('admin_dashboard.invite_seller')}
            >
              <Ionicons name="person-add" size={14} color="#ffffff" />
              <Text style={styles.inviteButtonText}>{t('admin_dashboard.invite_seller')}</Text>
            </TouchableOpacity>
            <View style={styles.sellerCountBadge}>
              <Text style={styles.sellerCountText}>{sellersData.length}</Text>
            </View>
          </View>
        </View>
        
        {sellersData.length > 0 ? (
          sellersData.map((seller) => (
            <View key={seller.id} style={styles.sellerCard}>
              <View style={styles.sellerInfo}>
                <View style={styles.sellerHeader}>
                  <View style={styles.sellerNameRow}>
                    {seller.business_logo_url ? (
                      <ZoomableImage
                        uri={seller.business_logo_url}
                        style={styles.sellerAvatar}
                        name={seller.full_name || seller.email}
                      />
                    ) : (
                      <View style={[styles.sellerAvatar, styles.sellerAvatarPlaceholder]}>
                        <Ionicons name="person" size={16} color="#3498db" />
                      </View>
                    )}
                    <Text style={styles.sellerName}>{seller.full_name || seller.email}</Text>
                  </View>
                  <View style={styles.statusContainer}>
                    {seller.status === 'approved' ? (
                      <View style={[styles.statusBadge, styles.approvedBadge]}>
                        <Ionicons name="checkmark-circle" size={12} color="#2ecc71" />
                        <Text style={styles.approvedText}>{t('admin_dashboard.approved')}</Text>
                      </View>
                    ) : seller.status === 'pending' ? (
                      <View style={[styles.statusBadge, styles.pendingBadge]}>
                        <Ionicons name="time-outline" size={12} color="#f39c12" />
                        <Text style={styles.pendingText}>{t('admin_dashboard.pending')}</Text>
                      </View>
                    ) : seller.status === 'rejected' ? (
                      <View style={[styles.statusBadge, styles.rejectedBadge]}>
                        <Ionicons name="close-circle" size={12} color="#e74c3c" />
                        <Text style={styles.rejectedText}>{t('admin_dashboard.rejected')}</Text>
                      </View>
                    ) : seller.status === 'inactive' ? (
                      <View style={[styles.statusBadge, styles.inactiveBadge]}>
                        <Ionicons name="eye-off-outline" size={12} color="#95a5a6" />
                        <Text style={styles.inactiveText}>{t('admin_dashboard.inactive')}</Text>
                      </View>
                    ) : (
                      <View style={[styles.statusBadge, styles.otherBadge]}>
                        <Ionicons name="help-circle-outline" size={12} color="#95a5a6" />
                        <Text style={styles.otherText}>{seller.status || t('admin_dashboard.status_unknown')}</Text>
                      </View>
                    )}
                  </View>
                </View>
                <Text style={styles.sellerEmail}>{seller.email}</Text>
                <Text style={styles.sellerPhone}>{seller.phone || t('admin_dashboard.no_phone')}</Text>
                <Text style={styles.sellerBusiness}>
                  {seller.business_name || t('admin_dashboard.business')} - {seller.business_location || t('admin_dashboard.business_location')}
                </Text>
                {branchInfo.structure === 'branch' && (
                  <View style={styles.sellerBranchRow}>
                    <Ionicons name="business-outline" size={11} color="#3498db" />
                    <Text style={styles.sellerBranch}>
                      Tawi: {seller.branch_name || 'Hakuna tawi'}
                    </Text>
                  </View>
                )}
                {branchInfo.structure === 'branch' && branchInfo.options.length > 0 && ['admin', 'super_admin', 'system_admin'].includes(userData.role) && (
                  <TouchableOpacity
                    style={styles.sellerBranchButton}
                    onPress={() => setBranchPickerSeller(seller)}
                    disabled={assigningBranchSellerId === seller.id}
                    activeOpacity={0.85}
                  >
                    {assigningBranchSellerId === seller.id ? (
                      <SmartCartLoader size="compact" color="#ffffff" />
                    ) : (
                      <>
                        <Ionicons name="swap-horizontal" size={13} color="#ffffff" />
                        <Text style={styles.sellerBranchButtonText}>Badili Tawi</Text>
                      </>
                    )}
                  </TouchableOpacity>
                )}
              </View>
              
              <View style={styles.sellerActions}>
                {seller.status === 'approved' ? (
                  <TouchableOpacity 
                    style={[styles.actionButton, styles.rejectButton]}
                    onPress={() => handleRejectSeller(seller.id)}
                    disabled={updatingSellerStatus === seller.id}
                  >
                    {updatingSellerStatus === seller.id ? (
                      <SmartCartLoader size="compact" color="#ffffff" />
                    ) : (
                      <>
                        <Ionicons name="close-circle" size={14} color="white" />
                        <Text style={styles.rejectButtonText}>{t('admin_dashboard.reject')}</Text>
                      </>
                    )}
                  </TouchableOpacity>
                ) : seller.status === 'pending' ? (
                  <>
                    <TouchableOpacity 
                      style={[styles.actionButton, styles.approveButton]}
                      onPress={() => handleApproveSeller(seller.id)}
                      disabled={updatingSellerStatus === seller.id}
                    >
                      {updatingSellerStatus === seller.id ? (
                        <SmartCartLoader size="compact" color="#ffffff" />
                      ) : (
                        <>
                          <Ionicons name="checkmark-circle" size={14} color="white" />
                          <Text style={styles.approveButtonText}>{t('admin_dashboard.approve')}</Text>
                        </>
                      )}
                    </TouchableOpacity>
                    <TouchableOpacity 
                      style={[styles.actionButton, styles.deleteButton]}
                      onPress={() => handleDeleteSeller(seller.id, seller.full_name || seller.email)}
                      disabled={updatingSellerStatus === seller.id}
                    >
                      <Ionicons name="trash-outline" size={14} color="white" />
                      <Text style={styles.deleteButtonText}>{t('admin_dashboard.delete')}</Text>
                    </TouchableOpacity>
                  </>
                ) : seller.status === 'rejected' ? (
                  // ✅ KUBADILISHWA: Sasa kuna button mbili kwa rejected sellers
                  <>
                    <TouchableOpacity 
                      style={[styles.actionButton, styles.approveButton]}
                      onPress={() => handleApproveSeller(seller.id)}
                      disabled={updatingSellerStatus === seller.id}
                    >
                      {updatingSellerStatus === seller.id ? (
                        <SmartCartLoader size="compact" color="#ffffff" />
                      ) : (
                        <>
                          <Ionicons name="refresh-outline" size={14} color="white" />
                          <Text style={styles.approveButtonText}>{t('admin_dashboard.restore')}</Text>
                        </>
                      )}
                    </TouchableOpacity>
                    <TouchableOpacity 
                      style={[styles.actionButton, styles.deletePermanentButton]}
                      onPress={() => handleDeleteSellerPermanently(seller.id, seller.full_name || seller.email)}
                      disabled={deletingSellerId === seller.id}
                    >
                      {deletingSellerId === seller.id ? (
                        <SmartCartLoader size="compact" color="#ffffff" />
                      ) : (
                        <>
                          <Ionicons name="trash" size={14} color="white" />
                          <Text style={styles.deletePermanentButtonText}>{t('admin_dashboard.delete_permanent')}</Text>
                        </>
                      )}
                    </TouchableOpacity>
                  </>
                ) : seller.status === 'inactive' ? (
                  <TouchableOpacity 
                    style={[styles.actionButton, styles.deletePermanentButton]}
                    onPress={() => handleDeleteSellerPermanently(seller.id, seller.full_name || seller.email)}
                    disabled={deletingSellerId === seller.id}
                  >
                    {deletingSellerId === seller.id ? (
                      <SmartCartLoader size="compact" color="#ffffff" />
                    ) : (
                      <>
                        <Ionicons name="trash" size={14} color="white" />
                        <Text style={styles.deletePermanentButtonText}>{t('admin_dashboard.delete_permanent')}</Text>
                      </>
                    )}
                  </TouchableOpacity>
                ) : null}
              </View>
            </View>
          ))
        ) : (
          <View style={styles.noSellers}>
            <Ionicons name="people-outline" size={48} color="#bdc3c7" />
            <Text style={styles.noSellersTitle}>{t('admin_dashboard.no_sellers')}</Text>
            <Text style={styles.noSellersText}>
              {t('admin_dashboard.no_sellers_text')}
            </Text>
          </View>
        )}
      </View>

      {/* Edit Profile Modal */}
      <Modal
        animationType="slide"
        transparent={true}
        visible={editModalVisible}
        onRequestClose={() => setEditModalVisible(false)}
      >
        <View style={styles.modalContainer}>
          <View style={styles.modalContent}>
            <View style={styles.modalHeader}>
              <Text style={styles.modalTitle}>
                {editFromScore
                  ? t('admin_dashboard.registration_modal_title')
                  : t('admin_dashboard.edit_profile')}
              </Text>
              <TouchableOpacity 
                onPress={() => setEditModalVisible(false)}
                style={styles.closeButton}
              >
                <Ionicons name="close" size={22} color="#7f8c8d" />
              </TouchableOpacity>
            </View>
            
            <ScrollView
              style={styles.modalScroll}
              showsVerticalScrollIndicator={false}
              keyboardShouldPersistTaps="handled"
            >
            {editFromScore && missingLabels.length > 0 && (
              <View style={styles.missingBanner}>
                <Text style={styles.missingBannerTitle}>
                  {t('admin_dashboard.registration_missing_title')}
                </Text>
                <View style={styles.scoreChips}>
                  {missingLabels.map((item) => (
                    <View key={item.id} style={styles.scoreChip}>
                      <Text style={styles.scoreChipText}>{item.label}</Text>
                    </View>
                  ))}
                </View>
              </View>
            )}

            <View style={styles.inputGroup}>
              <Text style={styles.inputLabel}>{t('admin_dashboard.profile_full_name')}</Text>
              <TextInput
                style={styles.input}
                placeholder={t('admin_dashboard.profile_full_name')}
                value={editFormData.name}
                onChangeText={(text) => setEditFormData(prev => ({ ...prev, name: text }))}
              />
            </View>
            
            <View style={styles.inputGroup}>
              <Text style={styles.inputLabel}>{t('admin_dashboard.profile_phone')}</Text>
              <TextInput
                style={styles.input}
                placeholder={t('admin_dashboard.profile_phone')}
                value={editFormData.phone}
                onChangeText={(text) => setEditFormData(prev => ({ ...prev, phone: text }))}
                keyboardType="phone-pad"
              />
            </View>
            
            <View style={styles.inputGroup}>
              <Text style={styles.inputLabel}>{t('admin_dashboard.profile_business_name')}</Text>
              <TextInput
                style={styles.input}
                placeholder={t('admin_dashboard.profile_business_name')}
                value={editFormData.businessName}
                onChangeText={(text) => setEditFormData(prev => ({ ...prev, businessName: text }))}
              />
              <Text style={styles.inputHelper}>
                {t('admin_dashboard.profile_helper')}
              </Text>
            </View>
            
            <View style={styles.inputGroup}>
              <Text style={styles.inputLabel}>{t('admin_dashboard.profile_business_location')}</Text>
              <TextInput
                style={styles.input}
                placeholder={t('admin_dashboard.profile_business_location')}
                value={editFormData.businessLocation}
                onChangeText={(text) => setEditFormData(prev => ({ ...prev, businessLocation: text }))}
              />
            </View>

            {/* Aina ya Biashara — same option list as the AI-import page. */}
            <View style={styles.inputGroup}>
              <Text style={styles.inputLabel}>{t('profile.business_type_label')}</Text>
              <View style={styles.bizTypeWrap}>
                {BIZ_TYPES.map((btype) => (
                  <TouchableOpacity
                    key={btype}
                    style={[
                      styles.bizTypeChip,
                      editFormData.businessType === btype && styles.bizTypeChipActive,
                    ]}
                    onPress={() => setEditFormData(prev => ({ ...prev, businessType: btype }))}
                  >
                    <Text style={[
                      styles.bizTypeText,
                      editFormData.businessType === btype && styles.bizTypeTextActive,
                    ]}>
                      {t('business_types.' + btype)}
                    </Text>
                  </TouchableOpacity>
                ))}
              </View>
            </View>

            {/* Maelezo mafupi ya Biashara — feeds the AI import feature. */}
            <View style={styles.inputGroup}>
              <Text style={styles.inputLabel}>{t('profile.business_description_label')}</Text>
              <TextInput
                style={[styles.input, styles.descriptionTextArea]}
                placeholder={t('profile.business_description_placeholder')}
                value={editFormData.businessDescription}
                onChangeText={(text) => setEditFormData(prev => ({ ...prev, businessDescription: text }))}
                multiline
                numberOfLines={3}
                textAlignVertical="top"
              />
              <Text style={styles.descriptionHint}>{t('profile.business_description_hint')}</Text>
            </View>

            {editFromScore && missingIdSet.has('logo') && (
              <TouchableOpacity
                style={styles.registrationAction}
                onPress={handleChangeLogo}
                disabled={logoUploading}
              >
                {logoUploading ? (
                  <SmartCartLoader size="compact" color="#3498db" />
                ) : (
                  <Ionicons name="image-outline" size={18} color="#3498db" />
                )}
                <Text style={styles.registrationActionText}>
                  {t('admin_dashboard.registration_upload_logo')}
                </Text>
                <Ionicons name="chevron-forward" size={18} color="#bdc3c7" />
              </TouchableOpacity>
            )}

            {editFromScore && missingIdSet.has('pinned') && (
              <TouchableOpacity
                style={styles.registrationAction}
                onPress={handleTrackLocation}
                disabled={locationTracking}
              >
                {locationTracking ? (
                  <SmartCartLoader size="compact" color="#3498db" />
                ) : (
                  <Ionicons name="navigate-outline" size={18} color="#3498db" />
                )}
                <Text style={styles.registrationActionText}>
                  {t('admin_dashboard.registration_update_location')}
                </Text>
                <Ionicons name="chevron-forward" size={18} color="#bdc3c7" />
              </TouchableOpacity>
            )}

            {/* Badilisha nenosiri */}
            <TouchableOpacity
              style={styles.changePasswordRow}
              onPress={() => setPasswordModalVisible(true)}
            >
              <Ionicons name="lock-closed-outline" size={18} color="#3498db" />
              <Text style={styles.changePasswordText}>{t('admin_dashboard.change_password')}</Text>
              <Ionicons name="chevron-forward" size={18} color="#bdc3c7" />
            </TouchableOpacity>
            </ScrollView>

            <View style={styles.modalButtons}>
              <TouchableOpacity 
                style={[styles.modalButton, styles.cancelButton]} 
                onPress={() => setEditModalVisible(false)}
                disabled={updatingProfile}
              >
                <Text style={styles.cancelButtonText}>{t('admin_dashboard.modal_cancel')}</Text>
              </TouchableOpacity>
              <TouchableOpacity 
                style={[styles.modalButton, styles.saveButton]} 
                onPress={handleUpdateProfile}
                disabled={updatingProfile}
              >
                {updatingProfile ? (
                  <SmartCartLoader size="compact" color="#ffffff" />
                ) : (
                  <Text style={styles.saveButtonText}>{t('admin_dashboard.modal_save')}</Text>
                )}
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </Modal>

      {/* Modali ya Kubadilisha Nenosiri */}
      <Modal
        animationType="slide"
        transparent={true}
        visible={passwordModalVisible}
        onRequestClose={closePasswordModal}
      >
        <View style={styles.modalContainer}>
          <View style={styles.modalContent}>
            <View style={styles.modalHeader}>
              <Text style={styles.modalTitle}>{t('admin_dashboard.change_password_title')}</Text>
              <TouchableOpacity onPress={closePasswordModal} style={styles.closeButton}>
                <Ionicons name="close" size={22} color="#7f8c8d" />
              </TouchableOpacity>
            </View>

            <ScrollView style={styles.modalScroll} keyboardShouldPersistTaps="handled" showsVerticalScrollIndicator={false}>
              <View style={styles.inputGroup}>
                <Text style={styles.inputLabel}>{t('admin_dashboard.current_password')} *</Text>
                <TextInput
                  style={styles.input}
                  placeholder={t('admin_dashboard.current_password_placeholder')}
                  secureTextEntry
                  value={passwordForm.current}
                  onChangeText={(text) => setPasswordForm(prev => ({ ...prev, current: text }))}
                />
              </View>

              <View style={styles.inputGroup}>
                <Text style={styles.inputLabel}>{t('admin_dashboard.new_password')} *</Text>
                <TextInput
                  style={styles.input}
                  placeholder={t('admin_dashboard.new_password_placeholder')}
                  secureTextEntry
                  value={passwordForm.newPass}
                  onChangeText={(text) => setPasswordForm(prev => ({ ...prev, newPass: text }))}
                />
              </View>

              <View style={styles.inputGroup}>
                <Text style={styles.inputLabel}>{t('admin_dashboard.confirm_password')} *</Text>
                <TextInput
                  style={styles.input}
                  placeholder={t('admin_dashboard.confirm_password_placeholder')}
                  secureTextEntry
                  value={passwordForm.confirm}
                  onChangeText={(text) => setPasswordForm(prev => ({ ...prev, confirm: text }))}
                />
              </View>
            </ScrollView>

            <View style={styles.modalButtons}>
              <TouchableOpacity
                style={[styles.modalButton, styles.cancelButton]}
                onPress={closePasswordModal}
                disabled={changingPassword}
              >
                <Text style={styles.cancelButtonText}>{t('admin_dashboard.modal_cancel')}</Text>
              </TouchableOpacity>
              <TouchableOpacity
                style={[styles.modalButton, styles.saveButton]}
                onPress={handleChangePassword}
                disabled={changingPassword || !passwordForm.current || !passwordForm.newPass || !passwordForm.confirm}
              >
                {changingPassword ? (
                  <SmartCartLoader size="compact" color="#ffffff" />
                ) : (
                  <Text style={styles.saveButtonText}>{t('admin_dashboard.change_password_save')}</Text>
                )}
              </TouchableOpacity>
            </View>
          </View>
        </View>
      </Modal>

      {/* Modali ya Kuweka Tawi la Muuzaji */}
      <Modal
        animationType="slide"
        transparent={true}
        visible={branchPickerSeller !== null}
        onRequestClose={() => {
          if (assigningBranchSellerId === null) setBranchPickerSeller(null);
        }}
      >
        <View style={styles.modalContainer}>
          <View style={styles.modalContent}>
            <View style={styles.modalHeader}>
              <Text style={styles.modalTitle}>Weka Tawi la Muuzaji</Text>
              <TouchableOpacity
                onPress={() => {
                  if (assigningBranchSellerId === null) setBranchPickerSeller(null);
                }}
                style={styles.closeButton}
              >
                <Ionicons name="close" size={22} color="#7f8c8d" />
              </TouchableOpacity>
            </View>

            <Text style={styles.branchPickerSellerName}>
              {branchPickerSeller?.full_name || branchPickerSeller?.email || ''}
            </Text>

            <ScrollView style={styles.modalScroll} showsVerticalScrollIndicator={false}>
              <TouchableOpacity
                style={[
                  styles.branchPickerRow,
                  branchPickerSeller && !branchPickerSeller.branch_id && styles.branchPickerRowActive,
                ]}
                disabled={assigningBranchSellerId !== null}
                onPress={() => handleAssignSellerBranch(branchPickerSeller, null)}
                activeOpacity={0.85}
              >
                <Ionicons name="remove-circle-outline" size={18} color="#7a8ba0" />
                <Text style={styles.branchPickerName}>Hakuna tawi</Text>
                {assigningBranchSellerId === branchPickerSeller?.id ? (
                  <SmartCartLoader size="compact" color="#3498db" />
                ) : branchPickerSeller && !branchPickerSeller.branch_id ? (
                  <Ionicons name="checkmark" size={18} color="#2ecc71" />
                ) : null}
              </TouchableOpacity>

              {branchInfo.options.map((branch: any) => {
                const selected = branchPickerSeller?.branch_id === branch.id;
                const busy = assigningBranchSellerId === branchPickerSeller?.id;
                return (
                  <TouchableOpacity
                    key={branch.id}
                    style={[styles.branchPickerRow, selected && styles.branchPickerRowActive]}
                    disabled={assigningBranchSellerId !== null}
                    onPress={() => handleAssignSellerBranch(branchPickerSeller, branch.id)}
                    activeOpacity={0.85}
                  >
                    <Ionicons name="business-outline" size={18} color="#3498db" />
                    <View style={{ flex: 1 }}>
                      <Text style={styles.branchPickerName}>{branch.branch_name}</Text>
                      <Text style={styles.branchPickerLocation}>
                        {branch.location || 'Eneo halijachukuliwa'}
                      </Text>
                    </View>
                    {selected ? (
                      busy ? (
                        <SmartCartLoader size="compact" color="#3498db" />
                      ) : (
                        <Ionicons name="checkmark" size={18} color="#2ecc71" />
                      )
                    ) : null}
                  </TouchableOpacity>
                );
              })}
            </ScrollView>
          </View>
        </View>
      </Modal>
    </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (tc: ThemeColors) => StyleSheet.create({
  screenSafe: {
    flex: 1,
    backgroundColor: tc.page,
  },
  container: {
    flex: 1,
    paddingHorizontal: 14,
  },
  scrollContent: {
    flexGrow: 1,
    paddingBottom: 40,
  },
  center: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    padding: 20,
  },
  loadingText: {
    marginTop: 12,
    fontSize: 15,
    color: '#666',
  },
  header: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    marginBottom: 18,
    paddingTop: 8,
  },
  headerLeft: {
    flex: 1,
    flexDirection: 'column',
    marginRight: 12,
  },
  titleContainer: {
    marginBottom: 8,
  },
  title: {
    fontSize: 20,
    fontWeight: 'bold',
    color: tc.ink,
    lineHeight: 24,
  },
  subtitle: {
    fontSize: 12,
    color: tc.muted,
    marginTop: 2,
    lineHeight: 16,
  },
  headerRight: {
    alignItems: 'flex-end',
  },
  iconButtonsRow: {
    flexDirection: 'row',
    marginBottom: 6,
  },
  iconButton: {
    padding: 6,
    marginLeft: 8,
  },
  userInfo: {
    alignItems: 'center',
  },
  logoutText: {
    fontSize: 9,
    color: '#e74c3c',
    marginTop: 1,
    fontWeight: '500',
  },
  // ✅ KUBADILISHWA: Ongeza styles kwa system admin button
  systemAdminButton: {
    flexDirection: 'row',
    alignItems: 'center',
    backgroundColor: '#f3e8ff',
    paddingHorizontal: 10,
    paddingVertical: 5,
    borderRadius: 6,
    borderWidth: 1,
    borderColor: '#d8b4fe',
    alignSelf: 'flex-start',
  },
  systemAdminText: {
    fontSize: 11,
    color: '#9b59b6',
    marginLeft: 4,
    fontWeight: '600',
  },
  businessCard: {
    backgroundColor: tc.card,
    padding: 16,
    borderRadius: 12,
    marginBottom: 16,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.08,
    shadowRadius: 4,
    elevation: 2,
  },
  branchCard: {
    backgroundColor: '#eef4fa',
    padding: 16,
    borderRadius: 12,
    marginBottom: 16,
  },
  branchCardHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 8,
  },
  branchCardTitle: { fontSize: 15, fontWeight: '800', color: '#2c3e50' },
  branchBadge: { backgroundColor: '#3498db', borderRadius: 20, paddingHorizontal: 9, paddingVertical: 4 },
  branchBadgeText: { fontSize: 10, fontWeight: '800', color: '#ffffff' },
  branchNameText: { fontSize: 15, fontWeight: '700', color: '#34495e' },
  branchLocationText: { fontSize: 12, color: '#7a8ba0', marginTop: 2 },
  branchListRow: {
    flexDirection: 'row',
    alignItems: 'flex-start',
    gap: 8,
    paddingVertical: 8,
    borderBottomWidth: 1,
    borderBottomColor: '#dbe7f3',
  },
  branchListName: { fontSize: 13, fontWeight: '700', color: '#2c3e50' },
  branchListLocation: { fontSize: 11, color: '#7a8ba0' },
  branchSwitchBtn: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 6,
    backgroundColor: '#3498db',
    borderRadius: 12,
    paddingVertical: 11,
    marginTop: 12,
  },
  branchSwitchText: { color: '#ffffff', fontWeight: '700', fontSize: 13 },
  scoreCard: {
    backgroundColor: tc.card,
    padding: 16,
    borderRadius: 12,
    marginBottom: 16,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.08,
    shadowRadius: 4,
    elevation: 2,
  },
  scoreHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
  },
  scoreTitleRow: {
    flexDirection: 'row',
    alignItems: 'center',
  },
  scoreTitle: {
    fontSize: 14,
    fontWeight: '600',
    color: tc.ink,
    marginLeft: 6,
  },
  scoreValue: {
    fontSize: 20,
    fontWeight: 'bold',
  },
  scoreBar: {
    height: 8,
    borderRadius: 4,
    backgroundColor: tc.soft,
    overflow: 'hidden',
    marginTop: 12,
  },
  scoreBarFill: {
    height: '100%',
    borderRadius: 4,
  },
  scoreHint: {
    fontSize: 12,
    color: tc.muted,
    marginTop: 8,
  },
  scoreChips: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    marginTop: 8,
  },
  scoreChip: {
    backgroundColor: '#fef3e2',
    borderRadius: 12,
    paddingHorizontal: 8,
    paddingVertical: 3,
    marginRight: 6,
    marginBottom: 6,
  },
  scoreChipText: {
    fontSize: 11,
    color: '#b9770e',
  },
  scoreActionRow: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'flex-end',
    marginTop: 2,
  },
  scoreAction: {
    fontSize: 12,
    fontWeight: '600',
    marginRight: 2,
  },
  missingBanner: {
    backgroundColor: '#fff8e1',
    borderRadius: 10,
    padding: 10,
    marginBottom: 14,
    borderWidth: 1,
    borderColor: '#ffe0a3',
  },
  missingBannerTitle: {
    fontSize: 12,
    fontWeight: '600',
    color: '#b9770e',
  },
  registrationAction: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 12,
    borderTopWidth: 1,
    borderTopColor: tc.line,
  },
  registrationActionText: {
    flex: 1,
    fontSize: 14,
    color: tc.ink,
    marginLeft: 10,
  },
  businessCardHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    marginBottom: 8,
  },
  businessCardInfo: {
    flex: 1,
    marginLeft: 12,
  },
  businessLogo: {
    width: 56,
    height: 56,
    borderRadius: 12,
    backgroundColor: '#e8f4fd',
  },
  businessLogoPlaceholder: {
    justifyContent: 'center',
    alignItems: 'center',
    borderWidth: 1,
    borderColor: '#d0e8f7',
    borderStyle: 'dashed',
  },
  logoUploadButton: {
    width: 36,
    height: 36,
    borderRadius: 18,
    backgroundColor: '#e8f4fd',
    justifyContent: 'center',
    alignItems: 'center',
  },
  businessName: {
    fontSize: 16,
    fontWeight: 'bold',
    color: tc.ink,
    marginBottom: 2,
  },
  businessLocation: {
    fontSize: 13,
    color: tc.muted,
    marginBottom: 2,
  },
  businessInfo: {
    fontSize: 13,
    color: tc.muted2,
    marginBottom: 8,
  },
  statusIndicator: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 6,
    paddingHorizontal: 10,
    backgroundColor: '#e8f6ef',
    borderRadius: 6,
    alignSelf: 'flex-start',
    marginBottom: 8,
  },
  trackLocationButton: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    backgroundColor: '#e67e22',
    paddingVertical: 11,
    paddingHorizontal: 12,
    borderRadius: 10,
    marginTop: 10,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 2 },
    shadowOpacity: 0.15,
    shadowRadius: 4,
    elevation: 3,
  },
  trackLocationButtonText: {
    color: 'white',
    fontWeight: 'bold',
    fontSize: 14,
    marginLeft: 7,
    letterSpacing: 0.3,
  },
  changePasswordRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    marginTop: 10,
    paddingVertical: 12,
    paddingHorizontal: 4,
    borderTopWidth: 1,
    borderTopColor: '#f0f0f0',
  },
  changePasswordText: {
    flex: 1,
    fontSize: 15,
    fontWeight: '600',
    color: tc.primary,
  },
  filterInfo: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingVertical: 6,
    paddingHorizontal: 10,
    backgroundColor: '#e3f2fd',
    borderRadius: 6,
    borderWidth: 1,
    borderColor: '#bbdefb',
  },
  filterText: {
    fontSize: 11,
    color: '#1976d2',
    marginLeft: 5,
    fontWeight: '500',
    flexShrink: 1,
    lineHeight: 14,
  },
  statusText: {
    fontSize: 11,
    color: '#27ae60',
    marginLeft: 5,
    fontWeight: '500',
  },
  section: {
    marginBottom: 24,
  },
  sectionHeader: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
    marginBottom: 12,
  },
  sectionTitle: {
    fontSize: 16,
    fontWeight: 'bold',
    color: tc.ink,
  },
  sellerCountBadge: {
    backgroundColor: '#3498db',
    paddingHorizontal: 10,
    paddingVertical: 4,
    borderRadius: 12,
    minWidth: 26,
    alignItems: 'center',
  },
  sellerCountText: {
    fontSize: 12,
    fontWeight: 'bold',
    color: 'white',
  },
  sectionHeaderActions: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 8,
    flexShrink: 1,
  },
  inviteButton: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 5,
    backgroundColor: '#2ecc71',
    paddingHorizontal: 10,
    paddingVertical: 7,
    borderRadius: 10,
  },
  inviteButtonText: {
    fontSize: 12,
    fontWeight: '800',
    color: '#ffffff',
  },
  // Seller Card Styles
  sellerCard: {
    backgroundColor: tc.card,
    padding: 14,
    borderRadius: 10,
    marginBottom: 10,
    shadowColor: '#000',
    shadowOffset: { width: 0, height: 1 },
    shadowOpacity: 0.05,
    shadowRadius: 3,
    elevation: 1,
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
  },
  sellerInfo: {
    flex: 1,
    marginRight: 12,
  },
  sellerHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'flex-start',
    marginBottom: 4,
  },
  sellerNameRow: {
    flexDirection: 'row',
    alignItems: 'center',
    flex: 1,
    marginRight: 8,
  },
  sellerAvatar: {
    width: 30,
    height: 30,
    borderRadius: 15,
    marginRight: 8,
    backgroundColor: '#e8f4fd',
  },
  sellerAvatarPlaceholder: {
    justifyContent: 'center',
    alignItems: 'center',
  },
  sellerName: {
    fontSize: 15,
    fontWeight: 'bold',
    color: tc.ink,
    flex: 1,
    lineHeight: 18,
  },
  sellerEmail: {
    fontSize: 13,
    color: tc.muted,
    marginBottom: 2,
  },
  sellerPhone: {
    fontSize: 13,
    color: tc.muted,
    marginBottom: 2,
  },
  sellerBusiness: {
    fontSize: 11,
    color: tc.muted2,
    marginTop: 4,
    lineHeight: 14,
  },
  sellerBranchRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 4,
    marginTop: 4,
  },
  sellerBranch: {
    fontSize: 11,
    color: '#3498db',
    fontWeight: '600',
    lineHeight: 14,
  },
  sellerBranchButton: {
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'center',
    gap: 5,
    alignSelf: 'flex-start',
    backgroundColor: '#3498db',
    borderRadius: 8,
    paddingHorizontal: 10,
    paddingVertical: 6,
    marginTop: 8,
  },
  sellerBranchButtonText: {
    color: '#ffffff',
    fontSize: 11,
    fontWeight: '700',
  },
  branchPickerSellerName: {
    fontSize: 13,
    color: tc.muted,
    marginBottom: 10,
  },
  branchPickerRow: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    paddingVertical: 12,
    paddingHorizontal: 10,
    borderRadius: 10,
    borderWidth: 1,
    borderColor: tc.page,
    marginBottom: 8,
  },
  branchPickerRowActive: {
    borderColor: '#3498db',
    backgroundColor: '#eef4fa',
  },
  branchPickerName: {
    fontSize: 14,
    fontWeight: '700',
    color: tc.ink,
  },
  branchPickerLocation: {
    fontSize: 11,
    color: tc.muted,
    marginTop: 2,
  },
  statusContainer: {
    alignSelf: 'flex-start',
  },
  statusBadge: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: 6,
    paddingVertical: 3,
    borderRadius: 10,
  },
  approvedBadge: {
    backgroundColor: '#e8f6ef',
  },
  pendingBadge: {
    backgroundColor: '#fff4e6',
  },
  rejectedBadge: {
    backgroundColor: '#fdedec',
  },
  inactiveBadge: {
    backgroundColor: '#f5f5f5',
  },
  otherBadge: {
    backgroundColor: tc.page,
  },
  approvedText: {
    fontSize: 10,
    color: '#27ae60',
    marginLeft: 3,
    fontWeight: '500',
  },
  pendingText: {
    fontSize: 10,
    color: '#f39c12',
    marginLeft: 3,
    fontWeight: '500',
  },
  rejectedText: {
    fontSize: 10,
    color: '#e74c3c',
    marginLeft: 3,
    fontWeight: '500',
  },
  inactiveText: {
    fontSize: 10,
    color: tc.muted2,
    marginLeft: 3,
    fontWeight: '500',
  },
  otherText: {
    fontSize: 10,
    color: tc.muted,
    marginLeft: 3,
    fontWeight: '500',
  },
  sellerActions: {
    flexDirection: 'column',
    gap: 6,
    minWidth: 90,
  },
  actionButton: {
    flexDirection: 'row',
    alignItems: 'center',
    paddingHorizontal: 10,
    paddingVertical: 7,
    borderRadius: 6,
    gap: 4,
    justifyContent: 'center',
  },
  approveButton: {
    backgroundColor: '#27ae60',
  },
  rejectButton: {
    backgroundColor: '#e74c3c',
  },
  deleteButton: {
    backgroundColor: '#95a5a6',
  },
  deletePermanentButton: {
    backgroundColor: '#c0392b',
  },
  approveButtonText: {
    color: 'white',
    fontSize: 11,
    fontWeight: '500',
  },
  rejectButtonText: {
    color: 'white',
    fontSize: 11,
    fontWeight: '500',
  },
  deleteButtonText: {
    color: 'white',
    fontSize: 11,
    fontWeight: '500',
  },
  deletePermanentButtonText: {
    color: 'white',
    fontSize: 11,
    fontWeight: '600',
  },
  noSellers: {
    alignItems: 'center',
    justifyContent: 'center',
    padding: 32,
    backgroundColor: tc.card,
    borderRadius: 10,
  },
  noSellersTitle: {
    fontSize: 17,
    color: tc.ink,
    marginTop: 10,
    fontWeight: 'bold',
  },
  noSellersText: {
    fontSize: 13,
    color: tc.muted2,
    marginTop: 6,
    textAlign: 'center',
    lineHeight: 18,
  },
  // Modal Styles
  modalContainer: {
    flex: 1,
    justifyContent: 'center',
    alignItems: 'center',
    backgroundColor: 'rgba(0,0,0,0.5)',
    padding: 16,
  },
  modalContent: {
    backgroundColor: tc.card,
    padding: 20,
    borderRadius: 14,
    width: '100%',
    maxWidth: 380,
  },
  modalHeader: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    marginBottom: 16,
  },
  modalTitle: {
    fontSize: 18,
    fontWeight: 'bold',
    color: tc.ink,
  },
  closeButton: {
    padding: 4,
  },
  inputGroup: {
    marginBottom: 14,
  },
  inputLabel: {
    fontSize: 13,
    fontWeight: '600',
    color: tc.ink,
    marginBottom: 5,
  },
  inputHelper: {
    fontSize: 10,
    color: '#f39c12',
    marginTop: 3,
    fontStyle: 'italic',
    lineHeight: 13,
  },
  input: {
    borderWidth: 1,
    borderColor: tc.line2,
    padding: 10,
    borderRadius: 6,
    fontSize: 15,
    backgroundColor: tc.page,
  },
  modalScroll: {
    maxHeight: '70%',
  },
  bizTypeWrap: {
    flexDirection: 'row',
    flexWrap: 'wrap',
    gap: 8,
  },
  bizTypeChip: {
    paddingHorizontal: 12,
    paddingVertical: 8,
    borderRadius: 20,
    borderWidth: 1,
    borderColor: tc.line2,
    backgroundColor: tc.card,
  },
  bizTypeChipActive: {
    backgroundColor: '#2ecc71',
    borderColor: '#27ae60',
  },
  bizTypeText: {
    fontSize: 13,
    color: tc.muted,
  },
  bizTypeTextActive: {
    color: 'white',
    fontWeight: 'bold',
  },
  descriptionTextArea: {
    minHeight: 90,
  },
  descriptionHint: {
    fontSize: 12,
    color: tc.muted2,
    fontStyle: 'italic',
    marginTop: 6,
  },
  modalButtons: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    marginTop: 20,
    gap: 10,
  },
  modalButton: {
    flex: 1,
    padding: 12,
    borderRadius: 6,
    alignItems: 'center',
    justifyContent: 'center',
  },
  cancelButton: {
    backgroundColor: '#95a5a6',
  },
  saveButton: {
    backgroundColor: '#3498db',
  },
  cancelButtonText: {
    color: 'white',
    fontSize: 15,
    fontWeight: '600',
  },
  saveButtonText: {
    color: 'white',
    fontSize: 15,
    fontWeight: '600',
  },
});