import React, { useState, useEffect, useRef } from 'react';
import { KioskLayout } from '@/layouts/KioskLayout';
import { FallbackModal } from './FallbackModal';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import {
  Check,
  CheckCircle2,
  AlertCircle,
  KeyRound,
  RefreshCw,
  SunMedium,
  ScanFace,
  ShieldCheck,
} from 'lucide-react';
import {
  assessLightingQuality,
  checkPythonEngineHealth,
  captureFrameBlob,
  detectFaceBoxFast,
  isFaceInsideGuide,
  loadFaceDetectionModel,
  recognizeFaceWithPython,
} from '@/lib/biometricEngine';
import axios from 'axios';
import { toast } from 'sonner';
import { formatLateLabel } from '@/lib/utils';

const ERROR_COOLDOWN_MS = {
  info: 3000,
  warning: 4000,
  error: 5000,
} as const;
const ERROR_TOAST_ID = 'kiosk-biometric-error';
const CAMERA_TOAST_ID = 'kiosk-camera-error';

export function KioskPage({ machineMode = false }: { machineMode?: boolean }) {
  const videoRef = useRef<HTMLVideoElement | null>(null);
  const streamRef = useRef<MediaStream | null>(null);
  const canvasRef = useRef<HTMLCanvasElement | null>(null);
  const overlayCanvasRef = useRef<HTMLCanvasElement | null>(null);

  const [masterReady, setMasterReady] = useState(false);
  const masterReadyRef = useRef(false);
  const refreshingRef = useRef(false);
  const nextRefreshAtRef = useRef(0);
  const masterVersionRef = useRef<string | null>(null);
  const [config, setConfig] = useState<any>(null);
  const [cachedEmployees, setCachedEmployees] = useState<any[]>([]);
  const [cameraActive, setCameraActive] = useState<boolean>(false);
  const [lighting, setLighting] = useState<{ status: string; label: string }>({
    status: 'good',
    label: 'Mendeteksi cahaya...',
  });

  const [scanStatus, setScanStatus] = useState<'idle' | 'scanning' | 'success' | 'cooldown'>('idle');
  const [cooldownSeconds, setCooldownSeconds] = useState<number>(0);
  const [lastResult, setLastResult] = useState<any>(null);
  const [failedCount, setFailedCount] = useState<number>(0);
  const [pythonEngineActive, setPythonEngineActive] = useState<boolean>(false);
  const [isFallbackOpen, setIsFallbackOpen] = useState<boolean>(false);
  const [challengeUI, setChallengeUI] = useState<{
    text: string;
    subtext: string;
    badgeClass: string;
    borderClass: string;
  }>({
    text: 'Hadap Lurus',
    subtext: 'Posisikan wajah di dalam bingkai',
    badgeClass: 'bg-indigo-500/20 text-indigo-400 border-indigo-500/40 animate-pulse',
    borderClass: 'border-white/30 scale-100',
  });

  const scanLockRef = useRef<boolean>(false);
  const isDetectingRef = useRef<boolean>(false);
  const isDrawingFaceBoxRef = useRef<boolean>(false);
  const livenessFramesRef = useRef<Blob[]>([]);
  const phaseProofRef = useRef<{ front?: Blob; slight_left?: Blob; slight_right?: Blob }>({});
  const errorCooldownTimeoutRef = useRef<number | null>(null);
  const errorCooldownIntervalRef = useRef<number | null>(null);
  const successTimeoutRef = useRef<number | null>(null);
  const serverOnlyTimerRef = useRef<number>(0);

  useEffect(() => {
    refreshMaster();
    const masterInterval = window.setInterval(() => {
      if (Date.now() >= nextRefreshAtRef.current) void refreshMaster();
    }, 2000);
    window.addEventListener('online', refreshMaster);
    const versionInterval = window.setInterval(async () => {
      if (refreshingRef.current || !masterReadyRef.current) return;
      try {
        const res = await axios.get('/api/kiosk/master-status', {timeout:4000});
        if (res.data.version && res.data.version !== masterVersionRef.current) {
          nextRefreshAtRef.current = 0;
        }
      } catch {}
    }, 5000);
    startCamera();
    loadFaceDetectionModel().catch(() => {});
    const engineHealthInterval = window.setInterval(async () => {
      const engineStatus = await checkPythonEngineHealth();
      setPythonEngineActive(engineStatus.available);
    }, 10000);

    return () => {
      stopCamera();
      window.clearInterval(engineHealthInterval);
      window.clearInterval(masterInterval);
      window.clearInterval(versionInterval);
      window.removeEventListener('online', refreshMaster);
      if (errorCooldownTimeoutRef.current !== null) {
        window.clearTimeout(errorCooldownTimeoutRef.current);
      }
      if (errorCooldownIntervalRef.current !== null) {
        window.clearInterval(errorCooldownIntervalRef.current);
      }
      if (successTimeoutRef.current !== null) {
        window.clearTimeout(successTimeoutRef.current);
      }
    };
  }, []);

  useEffect(() => {
    const faceBoxInterval = window.setInterval(async () => {
      if (
        !cameraActive ||
        !videoRef.current ||
        !overlayCanvasRef.current ||
        isDrawingFaceBoxRef.current ||
        isFallbackOpen
      ) {
        return;
      }

      isDrawingFaceBoxRef.current = true;
      try {
        const video = videoRef.current;
        const overlay = overlayCanvasRef.current;
        overlay.width = video.videoWidth || 640;
        overlay.height = video.videoHeight || 480;

        const context = overlay.getContext('2d');
        if (!context) return;

        context.clearRect(0, 0, overlay.width, overlay.height);
        const faceBox = await detectFaceBoxFast(video);
        if (faceBox) {
          context.strokeStyle = isFaceInsideGuide(faceBox, overlay.width, overlay.height) ? '#34d399' : '#f59e0b';
          context.lineWidth = 3;
          context.strokeRect(faceBox.x, faceBox.y, faceBox.width, faceBox.height);
        }
      } catch {
      } finally {
        isDrawingFaceBoxRef.current = false;
      }
    }, 300);

    return () => window.clearInterval(faceBoxInterval);
  }, [cameraActive, isFallbackOpen]);

  const refreshMaster = async () => {
    if (refreshingRef.current || scanLockRef.current || isDetectingRef.current) return;
    refreshingRef.current = true;
    nextRefreshAtRef.current = Date.now() + 60000;
    masterReadyRef.current = false;
    setMasterReady(false);
    try {
      const masterRes = await axios.post('/api/kiosk/master-sync', {}, { timeout: 180000 });
      const [configRes, employeesRes, health] = await Promise.all([
        axios.get('/api/kiosk/config'),
        axios.get('/api/kiosk/employees-cache'),
        checkPythonEngineHealth(),
      ]);
      const ids = configRes.data.allowed_company_ids;
      if (!Array.isArray(ids) || !ids.length || !health.available) {
        throw new Error('Company atau Face Engine belum siap.');
      }
      setConfig(configRes.data);
      setCachedEmployees(employeesRes.data.employees ?? []);
      setPythonEngineActive(true);
      masterVersionRef.current = masterRes.data.version ?? null;
      masterReadyRef.current = true;
      setMasterReady(true);
    } catch (err: any) {
      nextRefreshAtRef.current = Date.now() + 20000;
      toast.error(err.response?.data?.message || err.message || 'Sinkronisasi master belum berhasil.', { id: 'kiosk-master-sync' });
      setChallengeUI({
        text: 'Sinkronisasi belum berhasil',
        subtext: 'Kiosk akan mencoba kembali secara otomatis',
        badgeClass: 'bg-amber-500/20 text-amber-300 border-amber-500/40',
        borderClass: 'border-amber-400 scale-100',
      });
    } finally {
      refreshingRef.current = false;
    }
  };

  const startCamera = async () => {
    stopCamera();
    try {
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        toast.error('Akses kamera memerlukan HTTPS', {
          id: CAMERA_TOAST_ID,
          duration: ERROR_COOLDOWN_MS.error,
        });
        setCameraActive(false);
        return;
      }
      const stream = await navigator.mediaDevices.getUserMedia({
        video: {
          width: { ideal: 1280 },
          height: { ideal: 720 },
          facingMode: 'user',
        },
        audio: false,
      });
      streamRef.current = stream;
      if (videoRef.current) {
        videoRef.current.srcObject = stream;
        videoRef.current.onloadedmetadata = () => {
          videoRef.current?.play();
          setCameraActive(true);
        };
      }
    } catch (err: any) {
      setCameraActive(false);
      toast.error('Kamera tidak dapat diakses', {
        id: CAMERA_TOAST_ID,
        duration: ERROR_COOLDOWN_MS.error,
      });
    }
  };

  const stopCamera = () => {
    if (streamRef.current) {
      streamRef.current.getTracks().forEach((track) => {
        track.stop();
      });
      streamRef.current = null;
    }
    if (videoRef.current) {
      videoRef.current.srcObject = null;
    }
    setCameraActive(false);
  };

  const beginErrorCooldown = (
    message: string,
    severity: 'info' | 'warning' | 'error' = 'warning',
    openFallback: boolean = false
  ) => {
    if (errorCooldownTimeoutRef.current !== null) {
      window.clearTimeout(errorCooldownTimeoutRef.current);
    }
    if (errorCooldownIntervalRef.current !== null) {
      window.clearInterval(errorCooldownIntervalRef.current);
    }

    const cooldownMs = ERROR_COOLDOWN_MS[severity];
    const cooldownEndsAt = Date.now() + cooldownMs;
    scanLockRef.current = true;
    livenessFramesRef.current = [];
    phaseProofRef.current = {};
    serverOnlyTimerRef.current = 0;
    setScanStatus('cooldown');
    setCooldownSeconds(Math.ceil(cooldownMs / 1000));

    const toastOptions = { id: ERROR_TOAST_ID, duration: cooldownMs };
    if (severity === 'error') {
      toast.error(message, toastOptions);
    } else if (severity === 'info') {
      toast.info(message, toastOptions);
    } else {
      toast.warning(message, toastOptions);
    }

    if (openFallback) {
      openFallbackModal();
    }

    errorCooldownIntervalRef.current = window.setInterval(() => {
      setCooldownSeconds(Math.max(0, Math.ceil((cooldownEndsAt - Date.now()) / 1000)));
    }, 250);

    errorCooldownTimeoutRef.current = window.setTimeout(() => {
      if (errorCooldownIntervalRef.current !== null) {
        window.clearInterval(errorCooldownIntervalRef.current);
        errorCooldownIntervalRef.current = null;
      }
      errorCooldownTimeoutRef.current = null;
      setCooldownSeconds(0);
      setScanStatus('idle');
      scanLockRef.current = false;
      setChallengeUI({
        text: 'Hadap Lurus',
        subtext: 'Posisikan wajah di dalam bingkai',
        badgeClass: 'bg-indigo-500/20 text-indigo-400 border-indigo-500/40 animate-pulse',
        borderClass: 'border-white/30 scale-100',
      });
    }, cooldownMs);
  };

  const triggerRecognition = async (
    challengeType: string = 'FRONTAL',
    challengeFrames: Blob[] = []
  ) => {
    if (scanLockRef.current || !masterReadyRef.current) return;
    scanLockRef.current = true;
    setScanStatus('scanning');

    if (pythonEngineActive && videoRef.current) {
      const minRequired = challengeType === 'FRONTAL' ? 1 : Math.min(config?.settings?.min_consistent_frames || 1, config?.settings?.capture_frame_count || 1);
      const frames = [...challengeFrames];
      if (frames.length >= minRequired) {
        const allowedCompanyIds: number[] = (config?.allowed_company_ids ?? []).map(Number);
        const companyId = allowedCompanyIds.includes(Number(config?.location?.company_id))
          ? Number(config.location.company_id)
          : allowedCompanyIds[0];
        if (!companyId) {
          beginErrorCooldown('Company kiosk belum tersedia.', 'error');
          return;
        }
        const proyekId = config?.location?.proyek_id;
        const cabangId = config?.location?.cabang_id;

        let recRes: any;
        try {
          recRes = await recognizeFaceWithPython(
            frames,
            companyId,
            allowedCompanyIds,
            proyekId,
            cabangId,
            challengeType
          );
        } catch {
          setPythonEngineActive(false);
          beginErrorCooldown(
            'Koneksi ke mesin biometrik terputus. Gunakan jalur darurat ID dan PIN.',
            'error',
            true
          );
          return;
        }

        if (recRes.status === 'error' || recRes.decision === 'ERROR') {
          beginErrorCooldown(
            'Mesin biometrik gagal memproses wajah. Silakan coba lagi.',
            'error'
          );
          return;
        } else if (recRes.decision === 'VERIFIED' && recRes.employee) {
          const localEmployee = cachedEmployees.find((employee) =>
            Number(employee.id) === Number(recRes.employee.employee_id ?? recRes.employee.id) &&
            Number(employee.external_karyawan_id) === Number(recRes.employee.external_karyawan_id) &&
            Number(employee.company_id) === Number(recRes.employee.company_id)
          );
          if (!localEmployee) {
            beginErrorCooldown('Identitas gallery belum sinkron. Tunggu pembaruan data.', 'warning');
            return;
          }
          await executeAttendanceTap(
            localEmployee,
            recRes.confidence_score || recRes.top1_score || 0.85,
            recRes.is_cross_location,
            recRes,
            frames
          );
          return;
        } else if (recRes.decision === 'AMBIGUOUS' || recRes.status === 'ambiguous') {
          beginErrorCooldown(
            recRes.message || 'Ada lebih dari satu kandidat wajah. Gunakan jalur darurat ID dan PIN.',
            'warning',
            true
          );
          return;
        } else if (recRes.decision === 'RETRY') {
          beginErrorCooldown(recRes.message || 'Wajah belum dapat dipastikan, coba lagi');
          return;
        } else if (recRes.decision === 'SPOOF_REJECTED') {
          beginErrorCooldown(
            recRes.message || 'Verifikasi gagal: Keaslian wajah fisik tidak terdeteksi',
            'error'
          );
          return;
        } else if (recRes.decision === 'QUALITY_REJECTED') {
          if (recRes.reject_reason === 'FACE_NOT_DETECTED' || recRes.reject_reason === 'NO_FRAMES_SUBMITTED') {
            scanLockRef.current = false;
            setScanStatus('idle');
            return;
          }
          beginErrorCooldown(recRes.message || 'Kualitas frame wajah belum memenuhi standar');
          return;
        } else {
          setFailedCount((prev) => {
            const next = prev + 1;
            if (next >= (config?.settings?.max_failed_scans || 3)) {
              openFallbackModal();
              return 0;
            }
            return next;
          });
          beginErrorCooldown(recRes.message || 'Wajah tidak terdaftar dalam sistem', 'info');
          return;
        }
      }

      beginErrorCooldown('Kamera belum menangkap frame wajah yang cukup. Posisikan wajah lalu coba lagi.');
      return;
    }

    beginErrorCooldown(
      'Mesin biometrik tidak tersedia. Gunakan jalur darurat ID dan PIN.',
      'error',
      true
    );
  };

  useEffect(() => {
    let steadyFaceCount = 0;
    const loopInterval = setInterval(async () => {
      if (
        !videoRef.current ||
        !cameraActive ||
        scanLockRef.current ||
        isDetectingRef.current ||
        isFallbackOpen
      ) {
        return;
      }

      if (!masterReadyRef.current || !pythonEngineActive) {
        return;
      }

      const hasRegisteredFaces = cachedEmployees.some(
        (employee: any) => employee.has_biometric || (employee.embeddings && employee.embeddings.length > 0)
      );
      if (!hasRegisteredFaces) {
        setChallengeUI({
          text: 'Belum Ada Wajah Terdaftar',
          subtext: 'Daftarkan wajah karyawan melalui Mooding',
          badgeClass: 'bg-amber-500/20 text-amber-300 border-amber-500/40',
          borderClass: 'border-amber-400 scale-100',
        });
        return;
      }

      if (canvasRef.current) {
        const lightCheck = assessLightingQuality(videoRef.current, canvasRef.current);
        setLighting({ status: lightCheck.status, label: lightCheck.label });
      }

      isDetectingRef.current = true;

      try {
        serverOnlyTimerRef.current++;

        setChallengeUI({
          text: 'Hadap Lurus',
          subtext: 'Posisikan wajah di dalam bingkai',
          badgeClass: 'bg-sky-500/20 text-sky-300 border-sky-500/40 animate-pulse',
          borderClass: 'border-sky-400 scale-100 shadow-[0_0_25px_rgba(56,189,248,0.35)]',
        });

        if (videoRef.current.readyState >= 2) {
          const faceBox = await detectFaceBoxFast(videoRef.current);
          const faceInsideGuide = faceBox && isFaceInsideGuide(
            faceBox,
            videoRef.current.videoWidth,
            videoRef.current.videoHeight
          );
          if (faceInsideGuide) {
            steadyFaceCount++;
          } else {
            steadyFaceCount = 0;
            setChallengeUI({
              text: 'Masuk ke dalam bingkai',
              subtext: 'Seluruh wajah harus berada di dalam lingkaran',
              badgeClass: 'bg-amber-500/20 text-amber-300 border-amber-500/40',
              borderClass: 'border-amber-400 scale-100',
            });
          }

          const shouldScan = steadyFaceCount >= 2;
          if (shouldScan) {
            steadyFaceCount = 0;
            serverOnlyTimerRef.current = 0;
            const frame = await captureFrameBlob(videoRef.current);
            if (frame) {
              setChallengeUI({
                text: 'Memverifikasi...',
                subtext: 'Mencocokkan biometrik wajah...',
                badgeClass: 'bg-emerald-500/20 text-emerald-300 border-emerald-500/40 animate-pulse',
                borderClass: 'border-emerald-400 scale-100 shadow-[0_0_25px_rgba(52,211,153,0.35)]',
              });
              await triggerRecognition('FRONTAL', [frame]);
              return;
            }
          }
        }
      } catch (err) {
      } finally {
        isDetectingRef.current = false;
      }
    }, 120);

    return () => clearInterval(loopInterval);
  }, [cameraActive, cachedEmployees, config, pythonEngineActive, isFallbackOpen]);

  const generateUuid = () => {
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
      const r = (Math.random() * 16) | 0;
      const v = c === 'x' ? r : (r & 0x3) | 0x8;
      return v.toString(16);
    });
  };

  const blobToBase64 = (blob: Blob | null | undefined): Promise<string | null> => {
    if (!blob) return Promise.resolve(null);
    return new Promise((resolve) => {
      const reader = new FileReader();
      reader.onloadend = () => resolve(typeof reader.result === 'string' ? reader.result : null);
      reader.onerror = () => resolve(null);
      reader.readAsDataURL(blob);
    });
  };

  const executeAttendanceTap = async (
    employee: any,
    confidenceScore: number,
    isCrossLocation: boolean,
    verificationMeta?: any,
    capturedFrames: Blob[] = []
  ) => {
    scanLockRef.current = true;
    setScanStatus('scanning');

    const frontBlob = capturedFrames[0] || phaseProofRef.current.front || null;
    let proofPhotoBase64 = await blobToBase64(frontBlob);
    phaseProofRef.current = {};

    if (!proofPhotoBase64 && videoRef.current && videoRef.current.readyState >= 2) {
      try {
        const snapCanvas = document.createElement('canvas');
        snapCanvas.width = Math.min(videoRef.current.videoWidth || 640, 640);
        snapCanvas.height = Math.min(videoRef.current.videoHeight || 480, 480);
        const ctx = snapCanvas.getContext('2d');
        if (ctx) {
          ctx.drawImage(videoRef.current, 0, 0, snapCanvas.width, snapCanvas.height);
          proofPhotoBase64 = snapCanvas.toDataURL('image/jpeg', 0.85);
        }
      } catch (e) {}
    }

    const idempotencyKey = generateUuid();
    const now = new Date();
    const workDate = now.toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });
    const recordedAt = now.toISOString();

    const payload = {
      idempotency_key: idempotencyKey,
      employee_id: employee.id || employee.employee_id,
      kiosk_device_id: config?.device?.id || null,
      kiosk_location_id: config?.location?.id || null,
      work_date: workDate,
      auth_method: 'face_liveness',
      recorded_at: recordedAt,
      confidence_score: Math.round(confidenceScore * 1000) / 1000,
      liveness_passed: true,
      is_cross_location: isCrossLocation,
      proof_photo_base64: proofPhotoBase64,
      proof_photo_left_base64: null,
      proof_photo_right_base64: null,
      session_id: verificationMeta?.session_id || idempotencyKey,
      decision: verificationMeta?.decision || 'VERIFIED',
      reject_reason: verificationMeta?.reject_reason || null,
      top1_employee_id: verificationMeta?.top1_employee_id || verificationMeta?.employee?.employee_id || employee.id || employee.employee_id,
      top1_score: verificationMeta?.top1_score || confidenceScore,
      top2_employee_id: verificationMeta?.top2_employee_id || verificationMeta?.candidates?.[1]?.employee_id || null,
      top2_score: verificationMeta?.top2_score || null,
      score_margin: verificationMeta?.score_margin || null,
      passive_spoof_score: verificationMeta?.passive_spoof_score || null,
      active_liveness_type: verificationMeta?.challenge_type || 'FRONTAL',
      captured_frames: verificationMeta?.captured_frames || 1,
      consistent_frames: verificationMeta?.consistent_frames || 1,
      quality_score: verificationMeta?.quality_metrics?.quality_score || 100,
      blur_score: verificationMeta?.quality_metrics?.blur_score || null,
      brightness_score: verificationMeta?.quality_metrics?.brightness || null,
      pose_yaw: verificationMeta?.quality_metrics?.yaw || null,
      pose_pitch: verificationMeta?.quality_metrics?.pitch || null,
      pose_roll: verificationMeta?.quality_metrics?.roll || null,
      attestation_token: verificationMeta?.attestation_token || null,
      attestation_timestamp: verificationMeta?.attestation_timestamp || null,
    };

    if (!navigator.onLine) {
      beginErrorCooldown(
        'Verifikasi wajah membutuhkan koneksi server. Gunakan jalur darurat ID dan PIN.',
        'error',
        true
      );
      return;
    }

    try {
      const res = await axios.post('/api/kiosk/attendance-tap', payload);
      if (!['synced', 'duplicate_ignored', 'already_clocked_in'].includes(res.data.status)) {
        beginErrorCooldown(res.data.message || 'Absensi belum dikonfirmasi Mooding.', 'warning');
        return;
      }
      showSuccessResult({
        ...res.data,
        proof_photo_url: res.data.proof_photo_url || proofPhotoBase64,
      });
      setFailedCount(0);
    } catch (err: any) {
      beginErrorCooldown(
        err.response?.data?.message || 'Gagal memproses tap absensi. Silakan coba lagi.',
        'error'
      );
    }
  };

  const showSuccessResult = (resultData: any) => {
    if (errorCooldownTimeoutRef.current !== null) {
      window.clearTimeout(errorCooldownTimeoutRef.current);
      errorCooldownTimeoutRef.current = null;
    }
    if (errorCooldownIntervalRef.current !== null) {
      window.clearInterval(errorCooldownIntervalRef.current);
      errorCooldownIntervalRef.current = null;
    }
    toast.dismiss(ERROR_TOAST_ID);
    setCooldownSeconds(0);
    setLastResult(resultData);
    setScanStatus('success');

    if (successTimeoutRef.current !== null) {
      window.clearTimeout(successTimeoutRef.current);
    }
    successTimeoutRef.current = window.setTimeout(() => {
      setLastResult(null);
      setScanStatus('idle');
      scanLockRef.current = false;
      successTimeoutRef.current = null;
      serverOnlyTimerRef.current = 0;
      livenessFramesRef.current = [];
      phaseProofRef.current = {};
      setChallengeUI({
        text: 'Hadap Lurus',
        subtext: 'Posisikan wajah di dalam bingkai',
        badgeClass: 'bg-indigo-500/20 text-indigo-400 border-indigo-500/40 animate-pulse',
        borderClass: 'border-white/30 scale-100',
      });
    }, 3500);
  };

  const openFallbackModal = () => {
    stopCamera();
    serverOnlyTimerRef.current = 0;
    livenessFramesRef.current = [];
    phaseProofRef.current = {};
    if (overlayCanvasRef.current) {
      const ctx = overlayCanvasRef.current.getContext('2d');
      if (ctx) ctx.clearRect(0, 0, overlayCanvasRef.current.width, overlayCanvasRef.current.height);
    }
    setIsFallbackOpen(true);
  };

  const closeFallbackModal = () => {
    setIsFallbackOpen(false);
    startCamera();
  };

  const handleFallbackSuccess = (resultData: any) => {
    setIsFallbackOpen(false);
    showSuccessResult(resultData);
    startCamera();
  };

  const handleManualFallbackClick = () => {
    openFallbackModal();
  };

  return (
    <KioskLayout
      machineMode={machineMode}
      locationInfo={config?.location}
    >
      <div className={`mooding-kiosk-content flex w-full flex-1 flex-col p-3 md:p-5 ${machineMode ? 'mooding-machine-content' : ''}`}>
        <div className="flex-1 flex flex-col items-center justify-center">
          <div className="mooding-camera-frame relative aspect-4/3 w-full max-w-4xl overflow-hidden rounded-lg border-4 border-[#f3d570] bg-black/95 shadow-2xl">
            <video
              ref={videoRef}
              autoPlay
              playsInline
              muted
              className="w-full h-full object-cover transform -scale-x-100"
            />
            <canvas ref={canvasRef} className="hidden" />
            <canvas
              ref={overlayCanvasRef}
              className="absolute inset-0 w-full h-full pointer-events-none transform -scale-x-100"
            />

            <div className="absolute inset-0 pointer-events-none flex flex-col items-center justify-center">
              <div
                className={`w-64 h-80 rounded-[48%] border-4 transition-all duration-300 flex items-center justify-center relative ${
                  scanStatus === 'success'
                    ? 'border-emerald-500 scale-105 shadow-[0_0_40px_rgba(16,185,129,0.6)]'
                    : scanStatus === 'scanning'
                    ? 'border-primary animate-pulse scale-100 shadow-[0_0_30px_rgba(76,88,111,0.6)]'
                    : challengeUI.borderClass
                }`}
              >
                <div className="absolute top-2 left-1/2 -translate-x-1/2 w-8 h-1 bg-white/40 rounded-full" />

                {challengeUI.text.includes('Tengok') && (
                  <div className="absolute top-1/3 flex items-center justify-center text-indigo-400 bg-black/40 backdrop-blur-xs px-3 py-1.5 rounded-full animate-pulse">
                    <ScanFace className="h-6 w-6" />
                  </div>
                )}
                {challengeUI.text.includes('Terverifikasi') && (
                  <div className="absolute top-1/3 flex items-center justify-center text-emerald-400 bg-black/40 backdrop-blur-xs px-3 py-1.5 rounded-full animate-pulse">
                    <CheckCircle2 className="h-6 w-6" />
                  </div>
                )}
              </div>

              <div className="mt-4 pointer-events-auto">
                <div
                  className={`px-4 py-2 rounded-full border backdrop-blur-md flex items-center gap-2 shadow-lg transition-all duration-200 ${challengeUI.badgeClass}`}
                >
                  <ScanFace className="h-4 w-4 shrink-0" />
                  <div className="text-center">
                    <div className="text-xs font-bold leading-tight">{challengeUI.text}</div>
                    <div className="text-[10px] opacity-80">{challengeUI.subtext}</div>
                  </div>
                </div>
              </div>
            </div>

            <div className="absolute top-4 left-4 right-4 flex items-center justify-between pointer-events-none">
              <div className="flex items-center gap-2">
                <Badge
                  variant="outline"
                  className={`gap-1.5 backdrop-blur-md px-3 py-1 font-medium ${
                    lighting.status === 'good'
                      ? 'bg-emerald-500/20 text-emerald-300 border-emerald-500/30'
                      : 'bg-amber-500/20 text-amber-300 border-amber-500/30'
                  }`}
                >
                  <SunMedium className="h-3.5 w-3.5" />
                  <span>{lighting.label}</span>
                </Badge>

                <Badge
                  variant="outline"
                  className={`gap-1 backdrop-blur-md px-2.5 py-1 text-xs ${
                    pythonEngineActive
                      ? 'bg-purple-500/20 text-purple-300 border-purple-500/30'
                      : 'bg-amber-500/20 text-amber-300 border-amber-500/30'
                  }`}
                >
                  <ShieldCheck className="h-3 w-3" />
                  <span>{pythonEngineActive ? 'Server Liveness Aktif' : 'Menghubungkan Mesin Wajah'}</span>
                </Badge>
              </div>

              <Badge
                variant="outline"
                className="bg-black/40 text-white/90 border-white/20 backdrop-blur-md px-3 py-1 text-xs"
              >
                {masterReady ? cachedEmployees.filter((e: any) => e.has_biometric || (e.embeddings && e.embeddings.length > 0)).length + ' Wajah Terdaftar' : 'Sinkronisasi Master'}
              </Badge>
            </div>

            {scanStatus === 'success' && lastResult && (
              <div
                className="absolute inset-0 bg-black/75 backdrop-blur-xs flex items-center justify-center p-6"
                role="status"
                aria-live="polite"
              >
                <Card className="w-full max-w-md p-6 bg-card/95 border-emerald-500/40 shadow-2xl text-center space-y-4">
                  <div className="mx-auto flex h-20 w-20 items-center justify-center rounded-full bg-emerald-600 text-white shadow-md">
                    <Check className="h-11 w-11" strokeWidth={3} aria-hidden="true" />
                  </div>
                  <div>
                    <div className="text-lg font-bold text-emerald-700 dark:text-emerald-300">
                      Absensi Berhasil
                    </div>
                    <h3 className="text-xl font-bold tracking-tight text-foreground">
                      {lastResult.employee?.nama_karyawan}
                    </h3>
                    <div className="text-sm text-muted-foreground font-mono">
                      {lastResult.employee?.id_karyawan}
                    </div>
                  </div>
                  <div className="inline-flex items-center gap-2 px-3 py-1.5 rounded-full bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 font-semibold text-sm">
                    <CheckCircle2 className="h-4 w-4" aria-hidden="true" />
                    <span>{formatLateLabel(lastResult.status_label) || lastResult.message || 'Absen Berhasil'}</span>
                  </div>
                  <div className="text-xs text-muted-foreground">
                    Tercatat pukul: <span className="font-mono font-bold">{lastResult.recorded_time}</span>
                  </div>
                </Card>
              </div>
            )}

            {scanStatus === 'cooldown' && (
              <div
                className="absolute inset-0 bg-black/75 backdrop-blur-xs flex items-center justify-center p-6"
                role="status"
                aria-live="polite"
              >
                <Card className="w-full max-w-sm p-6 bg-card/95 border-amber-500/50 shadow-xl text-center space-y-4">
                  <div className="mx-auto flex h-16 w-16 items-center justify-center rounded-full bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/50">
                    <AlertCircle className="h-9 w-9" aria-hidden="true" />
                  </div>
                  <div>
                    <h3 className="text-lg font-bold text-foreground">Pemindaian Dijeda</h3>
                    <p className="mt-1 text-sm text-muted-foreground">
                      Kamera akan mencoba lagi dalam {cooldownSeconds} detik.
                    </p>
                  </div>
                </Card>
              </div>
            )}

          </div>

          <div className="mooding-camera-actions flex items-center justify-center gap-3 mt-4">
            <Button
              variant="outline"
              size="sm"
              onClick={handleManualFallbackClick}
              className="gap-2 text-xs font-semibold h-11 px-4 rounded-full border-amber-500/30 text-amber-700 dark:text-amber-300 hover:bg-amber-500/10"
            >
              <KeyRound className="h-3.5 w-3.5" />
              <span>Jalur Darurat (ID & PIN)</span>
            </Button>
          </div>
        </div>

      </div>

      <FallbackModal
        isOpen={isFallbackOpen}
        onClose={closeFallbackModal}
        videoRef={videoRef}
        locationInfo={config?.location}
        deviceInfo={config?.device}
        onSuccess={handleFallbackSuccess}
      />
    </KioskLayout>
  );
}
