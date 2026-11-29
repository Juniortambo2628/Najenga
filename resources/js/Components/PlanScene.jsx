import { useEffect, useRef, useState } from 'react';
import * as THREE from 'three';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';
import { planRatio, planWidthMetres, progressColour, progressOn, wallHeightFor, wallSegments, pinShownOn, WALL_HEIGHT_M } from '@/Utils/plan3d';

const PIN_COLOURS = { issue: 0xe11d48, photo: 0x0284c7, note: 0xf59e0b };
const WALL_THICKNESS = 0.14;

/**
 * The floor plan in 3D: the plan on the ground, each room's walls rising as
 * its zone's checkpoints were signed off by `date`, pins made by then above
 * them. Drag to turn, scroll or pinch to zoom; clicking a room picks it.
 */
export default function PlanScene({ plan, zones = [], date, selectedKey = null, onPick, className = '' }) {
    const mount = useRef(null);
    const world = useRef(null);
    const [unavailable, setUnavailable] = useState(false);

    // Build the scene once per plan.
    useEffect(() => {
        const el = mount.current;
        if (!el) return undefined;
        let renderer;
        try {
            renderer = new THREE.WebGLRenderer({ antialias: true, alpha: true });
        } catch {
            setUnavailable(true);
            return undefined;
        }
        renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 2));
        el.appendChild(renderer.domElement);

        const ratio = planRatio(plan);
        const widthM = planWidthMetres(plan);
        const depthM = widthM * ratio;
        const scene = new THREE.Scene();
        const camera = new THREE.PerspectiveCamera(42, 1, 0.1, widthM * 20);
        camera.position.set(widthM * 0.5 + widthM * 0.35, widthM * 0.62, depthM * 0.5 + depthM * 0.95);
        const controls = new OrbitControls(camera, renderer.domElement);
        controls.target.set(widthM / 2, 0, depthM / 2);
        controls.enableDamping = true;
        controls.maxPolarAngle = Math.PI / 2.05;
        controls.minDistance = 2;
        controls.maxDistance = widthM * 4;

        scene.add(new THREE.HemisphereLight(0xffffff, 0x334155, 1.6));
        const sun = new THREE.DirectionalLight(0xffffff, 1.4);
        sun.position.set(widthM * 0.2, widthM * 1.5, -depthM * 0.3);
        scene.add(sun);

        // The plan itself on the ground.
        const ground = new THREE.Mesh(new THREE.PlaneGeometry(widthM, depthM), new THREE.MeshLambertMaterial({ color: 0xffffff }));
        ground.rotation.x = -Math.PI / 2;
        ground.position.set(widthM / 2, 0, depthM / 2);
        scene.add(ground);
        if (plan.image_url) {
            new THREE.TextureLoader().load(plan.image_url, (texture) => {
                texture.colorSpace = THREE.SRGBColorSpace;
                ground.material.map = texture;
                ground.material.needsUpdate = true;
            });
        }

        // Each room: a tinted floor and its walls.
        const rooms = plan.rooms.map((room) => {
            const shape = new THREE.Shape(room.outline.map(([x, y]) => new THREE.Vector2(x * widthM, y * ratio * widthM)));
            const floor = new THREE.Mesh(new THREE.ShapeGeometry(shape), new THREE.MeshLambertMaterial({ transparent: true, opacity: 0.45, side: THREE.DoubleSide }));
            floor.rotation.x = Math.PI / 2;
            floor.position.y = 0.02;
            floor.userData.key = room.key;
            scene.add(floor);
            const wallMaterial = new THREE.MeshLambertMaterial({ transparent: true, opacity: 0.92 });
            const walls = wallSegments(room.outline, widthM, ratio).map(([x1, z1, x2, z2]) => {
                const length = Math.hypot(x2 - x1, z2 - z1);
                const wall = new THREE.Mesh(new THREE.BoxGeometry(length + WALL_THICKNESS, 1, WALL_THICKNESS), wallMaterial);
                wall.position.set((x1 + x2) / 2, 0.5, (z1 + z2) / 2);
                wall.rotation.y = -Math.atan2(z2 - z1, x2 - x1);
                wall.userData.key = room.key;
                scene.add(wall);
                return wall;
            });
            return { room, floor, walls, wallMaterial };
        });

        // Pins: a stick and a ball above the walls.
        const pins = (plan.pins || []).map((pin) => {
            const group = new THREE.Group();
            const colour = PIN_COLOURS[pin.kind] ?? 0xf59e0b;
            const stick = new THREE.Mesh(new THREE.CylinderGeometry(0.03, 0.03, WALL_HEIGHT_M + 0.4, 6), new THREE.MeshLambertMaterial({ color: 0x1f2937 }));
            stick.position.y = (WALL_HEIGHT_M + 0.4) / 2;
            const ball = new THREE.Mesh(new THREE.SphereGeometry(0.22, 16, 12), new THREE.MeshLambertMaterial({ color: colour }));
            ball.position.y = WALL_HEIGHT_M + 0.55;
            group.add(stick, ball);
            group.position.set(pin.x * widthM, 0, pin.y * ratio * widthM);
            scene.add(group);
            return { pin, group };
        });

        let fitted = false;
        const resize = () => {
            const { clientWidth: w, clientHeight: h } = el;
            if (!w || !h) return;
            renderer.setSize(w, h, false);
            renderer.domElement.style.width = '100%';
            renderer.domElement.style.height = '100%';
            camera.aspect = w / h;
            camera.updateProjectionMatrix();
            // The first time: on a tall, narrow view, stand back so the whole plan fits.
            if (!fitted) {
                fitted = true;
                const back = Math.max(1.3, 1.9 / camera.aspect);
                camera.position.sub(controls.target).multiplyScalar(back).add(controls.target);
            }
        };
        resize();
        const observer = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(resize) : null;
        observer?.observe(el);

        // Clicking a room picks it (a drag to turn the view doesn't).
        const raycaster = new THREE.Raycaster();
        let down = null;
        const onDown = (e) => { down = [e.clientX, e.clientY]; };
        const onUp = (e) => {
            if (!down || Math.hypot(e.clientX - down[0], e.clientY - down[1]) > 5) return;
            const r = renderer.domElement.getBoundingClientRect();
            raycaster.setFromCamera(new THREE.Vector2(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1), camera);
            const hit = raycaster.intersectObjects(rooms.flatMap((x) => [x.floor, ...x.walls]))[0];
            world.current?.onPick?.(hit ? hit.object.userData.key : null);
        };
        renderer.domElement.addEventListener('pointerdown', onDown);
        renderer.domElement.addEventListener('pointerup', onUp);

        let frame;
        const loop = () => {
            controls.update();
            renderer.render(scene, camera);
            frame = requestAnimationFrame(loop);
        };
        loop();

        world.current = { rooms, pins, onPick };
        return () => {
            cancelAnimationFrame(frame);
            observer?.disconnect();
            renderer.domElement.removeEventListener('pointerdown', onDown);
            renderer.domElement.removeEventListener('pointerup', onUp);
            controls.dispose();
            scene.traverse((o) => {
                o.geometry?.dispose();
                if (o.material) [].concat(o.material).forEach((m) => { m.map?.dispose(); m.dispose(); });
            });
            renderer.dispose();
            renderer.domElement.remove();
            world.current = null;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- rebuilt only for another plan or other rooms
    }, [plan.id, plan.rooms, plan.pins, plan.image_url]);

    // On each date (or pick), raise the walls and colour the rooms.
    useEffect(() => {
        const w = world.current;
        if (!w) return;
        w.onPick = onPick;
        const byId = Object.fromEntries(zones.map((z) => [z.id, z]));
        w.rooms.forEach(({ room, floor, walls, wallMaterial }) => {
            const progress = progressOn(byId[room.zone_id], date);
            const colour = progressColour(room.zone_id ? progress : null);
            const height = wallHeightFor(room.zone_id ? progress : 0);
            floor.material.color.setHex(colour);
            wallMaterial.color.setHex(colour);
            wallMaterial.emissive?.setHex(room.key === selectedKey ? 0x7f1d1d : 0x000000);
            walls.forEach((wall) => {
                wall.scale.y = height;
                wall.position.y = height / 2;
            });
        });
        w.pins.forEach(({ pin, group }) => {
            group.visible = pinShownOn(pin, date);
        });
    }, [zones, date, selectedKey, onPick, plan.id, plan.rooms, plan.pins]);

    return (
        <div ref={mount} className={`absolute inset-0 touch-none overflow-hidden rounded-xl bg-slate-900 ${className}`}>
            {unavailable && (
                <p role="alert" className="m-4 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200">
                    This browser can't draw 3D (WebGL is off or not supported). The side panel still shows each zone on the day.
                </p>
            )}
        </div>
    );
}
