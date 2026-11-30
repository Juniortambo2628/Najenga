import { useEffect, useRef, useState } from 'react';
import * as THREE from 'three';
import { OrbitControls } from 'three/examples/jsm/controls/OrbitControls.js';
import { FLOOR_STEP_M, openingsInMetres, planRatio, planWidthMetres, progressColour, progressOn, wallHeightFor, wallPieces, wallSegments, pinShownOn, WALL_HEIGHT_M } from '@/Utils/plan3d';

const PIN_COLOURS = { issue: 0xe11d48, photo: 0x0284c7, note: 0xf59e0b };
const WALL_THICKNESS = 0.14;

/**
 * The floor plan in 3D: the plan on the ground, each room's walls (with their
 * doors and windows) rising as its zone's checkpoints were signed off by
 * `date`, pins made by then above them. `floors`, the project's other plans,
 * stand above or below it by level; their rooms are picked as "planId:key".
 * Drag to turn, scroll or pinch to zoom; clicking a room picks it.
 */
export default function PlanScene({ plan, floors = [], zones = [], date, selectedKey = null, onPick, className = '' }) {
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

        // The plan, and with `floors` the project's other plans stacked by level.
        const widthM = planWidthMetres(plan);
        const depthM = widthM * planRatio(plan);
        const stack = [plan, ...floors];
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

        const rooms = [];
        const pins = [];
        stack.forEach((floorPlan) => {
            const own = floorPlan === plan;
            const ratio = planRatio(floorPlan);
            const w = own ? widthM : planWidthMetres(floorPlan);
            const d = w * ratio;
            const y0 = ((floorPlan.level ?? 0) - (plan.level ?? 0)) * FLOOR_STEP_M;
            const openings = openingsInMetres(floorPlan, w);

            // The plan itself as the floor; another floor's slab is see-through.
            const ground = new THREE.Mesh(new THREE.PlaneGeometry(w, d), new THREE.MeshLambertMaterial({ color: 0xffffff, transparent: !own, opacity: own ? 1 : 0.35, side: THREE.DoubleSide }));
            ground.rotation.x = -Math.PI / 2;
            ground.position.set(w / 2, y0, d / 2);
            scene.add(ground);
            if (floorPlan.image_url) {
                new THREE.TextureLoader().load(floorPlan.image_url, (texture) => {
                    texture.colorSpace = THREE.SRGBColorSpace;
                    ground.material.map = texture;
                    ground.material.needsUpdate = true;
                });
            }

            // Each room: a tinted floor and its walls, with doors and windows cut out.
            floorPlan.rooms.forEach((room) => {
                const key = own ? room.key : `${floorPlan.id}:${room.key}`;
                const shape = new THREE.Shape(room.outline.map(([x, y]) => new THREE.Vector2(x * w, y * ratio * w)));
                const floor = new THREE.Mesh(new THREE.ShapeGeometry(shape), new THREE.MeshLambertMaterial({ transparent: true, opacity: 0.45, side: THREE.DoubleSide }));
                floor.rotation.x = Math.PI / 2;
                floor.position.y = y0 + 0.02;
                floor.userData.key = key;
                scene.add(floor);
                const wallMaterial = new THREE.MeshLambertMaterial({ transparent: true, opacity: 0.92 });
                // Built at full height; the group is scaled to how far the zone was.
                const walls = new THREE.Group();
                walls.position.y = y0;
                const meshes = [];
                wallSegments(room.outline, w, ratio).forEach((segment) => {
                    const [x1, z1, x2, z2] = segment;
                    const length = Math.hypot(x2 - x1, z2 - z1);
                    const angle = -Math.atan2(z2 - z1, x2 - x1);
                    wallPieces(segment, openings).forEach((piece) => {
                        // A piece that runs to a corner reaches past it, so corners close.
                        const grow = (piece.from === 0 ? WALL_THICKNESS / 2 : 0) + (piece.to === length ? WALL_THICKNESS / 2 : 0);
                        const mid = (piece.from + piece.to) / 2 + ((piece.to === length ? WALL_THICKNESS / 4 : 0) - (piece.from === 0 ? WALL_THICKNESS / 4 : 0));
                        const mesh = new THREE.Mesh(new THREE.BoxGeometry(piece.to - piece.from + grow, piece.top - piece.bottom, WALL_THICKNESS), wallMaterial);
                        mesh.position.set(x1 + ((x2 - x1) / length) * mid, (piece.bottom + piece.top) / 2, z1 + ((z2 - z1) / length) * mid);
                        mesh.rotation.y = angle;
                        mesh.userData.key = key;
                        walls.add(mesh);
                        meshes.push(mesh);
                    });
                });
                scene.add(walls);
                rooms.push({ room, key, floor, walls, meshes, wallMaterial });
            });

            // Pins: a stick and a ball above the walls.
            (floorPlan.pins || []).forEach((pin) => {
                const group = new THREE.Group();
                const colour = PIN_COLOURS[pin.kind] ?? 0xf59e0b;
                const stick = new THREE.Mesh(new THREE.CylinderGeometry(0.03, 0.03, WALL_HEIGHT_M + 0.4, 6), new THREE.MeshLambertMaterial({ color: 0x1f2937 }));
                stick.position.y = (WALL_HEIGHT_M + 0.4) / 2;
                const ball = new THREE.Mesh(new THREE.SphereGeometry(0.22, 16, 12), new THREE.MeshLambertMaterial({ color: colour }));
                ball.position.y = WALL_HEIGHT_M + 0.55;
                group.add(stick, ball);
                group.position.set(pin.x * w, y0, pin.y * ratio * w);
                scene.add(group);
                pins.push({ pin, group });
            });
        });
        // With floors above, look at the middle of the stack.
        const levels = stack.map((f) => ((f.level ?? 0) - (plan.level ?? 0)) * FLOOR_STEP_M);
        const middle = (Math.min(...levels) + Math.max(...levels)) / 2;
        controls.target.y = middle;
        camera.position.y += middle;
        // Stand back far enough to see the whole stack.
        const span = Math.max(...levels) - Math.min(...levels);
        if (span > 0) camera.position.sub(controls.target).multiplyScalar(1 + (span / widthM) * 1.5).add(controls.target);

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
            const hit = raycaster.intersectObjects(rooms.flatMap((x) => [x.floor, ...x.meshes]))[0];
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
    }, [plan.id, plan.rooms, plan.pins, plan.openings, plan.image_url, floors]);

    // On each date (or pick), raise the walls and colour the rooms.
    useEffect(() => {
        const w = world.current;
        if (!w) return;
        w.onPick = onPick;
        const byId = Object.fromEntries(zones.map((z) => [z.id, z]));
        w.rooms.forEach(({ room, key, floor, walls, wallMaterial }) => {
            const progress = progressOn(byId[room.zone_id], date);
            const colour = progressColour(room.zone_id ? progress : null);
            const height = wallHeightFor(room.zone_id ? progress : 0);
            floor.material.color.setHex(colour);
            wallMaterial.color.setHex(colour);
            wallMaterial.emissive?.setHex(key === selectedKey ? 0x7f1d1d : 0x000000);
            walls.scale.y = height / WALL_HEIGHT_M;
        });
        w.pins.forEach(({ pin, group }) => {
            group.visible = pinShownOn(pin, date);
        });
    }, [zones, date, selectedKey, onPick, plan.id, plan.rooms, plan.pins, plan.openings, floors]);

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
